<?php

declare(strict_types=1);

namespace Xima\XimaOauth2Extended\Tests\Functional\UserFactory;

use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Provider\GenericResourceOwner;
use League\OAuth2\Client\Token\AccessToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use Waldhacker\Oauth2Client\Events\BackendUserLookupEvent;
use Waldhacker\Oauth2Client\Events\FrontendUserLookupEvent;
use Waldhacker\Oauth2Client\Identity\IdentityService;
use Xima\XimaOauth2Extended\EventListener\BackendUserLookup;
use Xima\XimaOauth2Extended\ResourceResolver\GenericResourceResolver;
use Xima\XimaOauth2Extended\ResourceResolver\ResolverOptions;
use Xima\XimaOauth2Extended\Tests\Functional\InMemoryLogger;
use Xima\XimaOauth2Extended\UserFactory\BackendUserFactory;
use Xima\XimaOauth2Extended\UserFactory\FrontendUserFactory;

final class UserLinkingTest extends FunctionalTestCase
{
    private const BACKEND_USERS = 10;

    protected array $coreExtensionsToLoad = [
        'setup',
    ];

    protected array $testExtensionsToLoad = [
        'co-stack/typo3-oauth2-client',
        'xima/xima-oauth2-extended',
    ];

    private InMemoryLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/Fixtures/users.csv');
        $this->logger = new InMemoryLogger();
    }

    #[Test]
    public function verifiedEmailLinksTheExistingEditorOnce(): void
    {
        $claims = ['sub' => 'editor', 'email' => 'editor@example.org', 'email_verified' => true, 'name' => 'Remote'];

        self::assertSame(2, $this->backendFactory($claims)->registerRemoteUser()['uid'] ?? null);
        self::assertSame(2, $this->backendFactory($claims)->registerRemoteUser()['uid'] ?? null);
        self::assertSame([2], $this->identityParents('tx_oauth2_beuser_provider_configuration', 'editor'));
        self::assertSame(1, $this->fetchUser('be_users', 2)['tx_oauth2_client_configs']);
    }

    #[Test]
    public function missingEmailVerifiedClaimDoesNotLinkByDefault(): void
    {
        $claims = ['sub' => 'editor', 'email' => 'editor@example.org', 'name' => 'Remote'];

        self::assertNull($this->backendFactory($claims, ['createBackendUser' => true])->registerRemoteUser());
        self::assertSame([], $this->identityParents('tx_oauth2_beuser_provider_configuration', 'editor'));
        self::assertSame(self::BACKEND_USERS, $this->countRows('be_users'));
        self::assertStringContainsString('from provider "mock" denied: the IdP sends no email_verified claim', $this->logger->messages());
        self::assertStringContainsString('"Manage providers" after a password login', $this->logger->messages());
    }

    #[Test]
    public function missingEmailVerifiedClaimLinksIfTheProviderIsTrusted(): void
    {
        $claims = ['sub' => 'editor', 'email' => 'editor@example.org', 'name' => 'Remote'];
        $options = ['trustEmailForLinking' => true];

        self::assertSame(2, $this->backendFactory($claims, $options)->registerRemoteUser()['uid'] ?? null);
        self::assertSame(2, $this->backendFactory($claims, $options)->registerRemoteUser()['uid'] ?? null);
        self::assertSame([2], $this->identityParents('tx_oauth2_beuser_provider_configuration', 'editor'));
        self::assertSame(1, $this->fetchUser('be_users', 2)['tx_oauth2_client_configs']);
    }

    #[Test]
    public function usernameMatchIsGatedByTheTrustSettingToo(): void
    {
        $claims = ['sub' => 'editor', 'username' => 'editor', 'email' => 'not-the-editor@example.org', 'name' => 'Remote'];

        self::assertNull($this->backendFactory($claims)->registerRemoteUser());
        self::assertSame([], $this->identityParents('tx_oauth2_beuser_provider_configuration', 'editor'));

        self::assertSame(2, $this->backendFactory($claims, ['trustEmailForLinking' => true])->registerRemoteUser()['uid'] ?? null);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unacceptedEmailVerifiedClaimDataProvider(): iterable
    {
        yield 'false' => [false];
        yield 'null' => [null];
        yield 'string "false"' => ['false'];
        yield 'invalid string' => ['maybe'];
        yield 'zero' => [0];
    }

    #[Test]
    #[DataProvider('unacceptedEmailVerifiedClaimDataProvider')]
    public function presentEmailVerifiedClaimNotAcceptedAsTrueDeniesEvenIfTrusted(mixed $emailVerified): void
    {
        $claims = ['sub' => 'editor', 'email' => 'editor@example.org', 'email_verified' => $emailVerified, 'name' => 'Remote'];

        self::assertNull($this->backendFactory($claims, ['trustEmailForLinking' => true, 'createBackendUser' => true])->registerRemoteUser());
        self::assertSame([], $this->identityParents('tx_oauth2_beuser_provider_configuration', 'editor'));
        self::assertSame(self::BACKEND_USERS, $this->countRows('be_users'));
        self::assertStringContainsString('the email address is not verified', $this->logger->messages());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function malformedTrustSettingDataProvider(): iterable
    {
        yield 'string "true"' => ['true'];
        yield 'string "1"' => ['1'];
        yield 'integer 1' => [1];
    }

    #[Test]
    #[DataProvider('malformedTrustSettingDataProvider')]
    public function malformedTrustSettingFailsClosed(mixed $setting): void
    {
        $claims = ['sub' => 'editor', 'email' => 'editor@example.org', 'name' => 'Remote'];

        self::assertNull($this->backendFactory($claims, ['trustEmailForLinking' => $setting])->registerRemoteUser());
        self::assertSame([], $this->identityParents('tx_oauth2_beuser_provider_configuration', 'editor'));
    }

    #[Test]
    public function trustSettingAppliesOnlyToItsOwnProvider(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['xima_oauth2_extended'] = [
            'linkExistingUsers' => '1',
            'oauth2_client_providers' => [
                'trusted' => ['resolverClassName' => GenericResourceResolver::class, 'trustEmailForLinking' => true],
                'untrusted' => ['resolverClassName' => GenericResourceResolver::class],
            ],
        ];
        $claims = ['sub' => 'editor', 'email' => 'editor@example.org', 'name' => 'Remote'];

        self::assertNull($this->dispatchBackendLookup('untrusted', $claims)->getTypo3User());
        self::assertNull($this->dispatchBackendLookup('unconfigured', $claims)->getTypo3User());
        self::assertSame(2, $this->dispatchBackendLookup('trusted', $claims)->getTypo3User()['uid'] ?? null);
        self::assertSame([2], $this->identityParents('tx_oauth2_beuser_provider_configuration', 'editor'));
    }

    #[Test]
    public function disabledSettingPreventsLinkingDespiteTrust(): void
    {
        $claims = ['sub' => 'editor', 'email' => 'editor@example.org', 'name' => 'Remote'];

        self::assertNull($this->backendFactory($claims, ['trustEmailForLinking' => true], false)->registerRemoteUser());
        self::assertSame([], $this->identityParents('tx_oauth2_beuser_provider_configuration', 'editor'));
    }

    #[Test]
    public function disabledSettingPreventsLinking(): void
    {
        $claims = ['sub' => 'editor', 'email' => 'editor@example.org', 'email_verified' => true, 'name' => 'Remote'];

        self::assertNull($this->backendFactory($claims, [], false)->registerRemoteUser());
        self::assertSame([], $this->identityParents('tx_oauth2_beuser_provider_configuration', 'editor'));
    }

    #[Test]
    public function unverifiedEmailDoesNotLink(): void
    {
        $claims = ['sub' => 'editor', 'email' => 'editor@example.org', 'email_verified' => false, 'name' => 'Remote'];

        self::assertNull($this->backendFactory($claims, ['createBackendUser' => true])->registerRemoteUser());
        self::assertSame([], $this->identityParents('tx_oauth2_beuser_provider_configuration', 'editor'));
        self::assertSame(self::BACKEND_USERS, $this->countRows('be_users'));
    }

    #[Test]
    public function administratorsAreNeverLinkedEvenIfTrusted(): void
    {
        $claims = ['sub' => 'admin', 'username' => 'admin', 'email' => 'admin@example.org', 'name' => 'Remote'];

        self::assertNull($this->backendFactory($claims, ['trustEmailForLinking' => true, 'createBackendUser' => true])->registerRemoteUser());
        self::assertSame([], $this->identityParents('tx_oauth2_beuser_provider_configuration', 'admin'));
        self::assertSame('Admin', $this->fetchUser('be_users', 1)['realName']);
        self::assertSame(self::BACKEND_USERS, $this->countRows('be_users'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function deniedMatchDataProvider(): iterable
    {
        yield 'disabled user' => [['sub' => 'other', 'username' => 'disabled', 'email' => 'disabled@example.org']];
        yield 'expired user' => [['sub' => 'other', 'email' => 'expired@example.org']];
        yield 'user not active yet' => [['sub' => 'other', 'email' => 'future@example.org']];
        yield 'username and email match different users' => [['sub' => 'other', 'username' => 'twin', 'email' => 'twin@example.org']];
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[Test]
    #[DataProvider('deniedMatchDataProvider')]
    public function deniedMatchesNeitherLinkNorCreateEvenIfTrusted(array $claims): void
    {
        self::assertNull($this->backendFactory($claims + ['name' => 'Remote'], ['trustEmailForLinking' => true, 'createBackendUser' => true])->registerRemoteUser());
        self::assertSame([], $this->identityParents('tx_oauth2_beuser_provider_configuration', 'other'));
        self::assertSame(self::BACKEND_USERS, $this->countRows('be_users'));
        self::assertSame(1, $this->fetchUser('be_users', 3)['disable']);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function identityOfUnusableUserDataProvider(): iterable
    {
        yield 'disabled' => ['disabled', 3];
        yield 'expired' => ['expired-linked', 10];
    }

    #[Test]
    #[DataProvider('identityOfUnusableUserDataProvider')]
    public function identityOfDisabledOrExpiredUserNeitherLogsInNorCreatesAUser(string $identifier, int $userUid): void
    {
        $claims = ['sub' => $identifier, 'email' => 'new@example.org', 'email_verified' => true, 'name' => 'Remote'];

        self::assertNull($this->backendFactory($claims, ['createBackendUser' => true, 'trustEmailForLinking' => true])->registerRemoteUser());
        self::assertSame([$userUid], $this->identityParents('tx_oauth2_beuser_provider_configuration', $identifier));
        self::assertSame(self::BACKEND_USERS, $this->countRows('be_users'));
        self::assertSame(1, $this->fetchUser('be_users', 3)['disable']);
    }

    #[Test]
    public function alreadyLinkedUserLogsInWithoutEmailVerifiedClaimAndWithoutTrust(): void
    {
        $claims = ['sub' => 'entra-linked', 'email' => 'changed@example.org', 'name' => 'Remote'];

        self::assertSame(5, $this->backendFactory($claims, [], false)->registerRemoteUser()['uid'] ?? null);
        self::assertSame([5], $this->identityParents('tx_oauth2_beuser_provider_configuration', 'entra-linked'));
        self::assertSame(1, $this->fetchUser('be_users', 5)['tx_oauth2_client_configs']);
    }

    #[Test]
    public function duplicateIdentityRowsOfOneEnabledUserStillLogIn(): void
    {
        $claims = ['sub' => 'duplicate', 'email' => 'duplicate@example.org', 'name' => 'Remote'];

        self::assertSame(4, $this->backendFactory($claims, [], false)->registerRemoteUser()['uid'] ?? null);
        self::assertSame(4, $this->backendFactory($claims, [], false)->registerRemoteUser()['uid'] ?? null);
        self::assertSame([4, 4], $this->identityParents('tx_oauth2_beuser_provider_configuration', 'duplicate'));
        self::assertSame(2, $this->fetchUser('be_users', 4)['tx_oauth2_client_configs']);
    }

    #[Test]
    public function createdBackendUserIsLinkedOnce(): void
    {
        $claims = ['sub' => 'brand-new', 'email' => 'brand-new@example.org', 'name' => 'Remote'];

        $created = $this->backendFactory($claims, ['createBackendUser' => true])->registerRemoteUser();
        self::assertIsArray($created);
        self::assertSame((int)$created['uid'], $this->backendFactory($claims, ['createBackendUser' => true])->registerRemoteUser()['uid'] ?? null);
        self::assertSame([(int)$created['uid']], $this->identityParents('tx_oauth2_beuser_provider_configuration', 'brand-new'));
        self::assertSame(1, $this->fetchUser('be_users', (int)$created['uid'])['tx_oauth2_client_configs']);
        self::assertSame(self::BACKEND_USERS + 1, $this->countRows('be_users'));
    }

    #[Test]
    public function failedIdentityLinkIsLoggedAndStopsTheLogin(): void
    {
        // The identity service refuses an empty remote id, so the link fails after the user was found
        $claims = ['sub' => '', 'email' => 'editor@example.org', 'email_verified' => true, 'name' => 'Remote'];

        self::assertNull($this->backendFactory($claims)->registerRemoteUser());
        self::assertSame(0, $this->fetchUser('be_users', 2)['tx_oauth2_client_configs']);
        self::assertStringContainsString(
            'OAuth2 login of remote user "" from provider "mock" failed: the identity could not be linked to user 2 (InvalidArgumentException, code 1796300005)',
            $this->logger->messages()
        );
        self::assertStringNotContainsString('token', $this->logger->messages());
    }

    #[Test]
    public function frontendUserInTheStorageFolderIsLinkedOnce(): void
    {
        $claims = ['sub' => 'member', 'email' => 'member@example.org', 'email_verified' => true, 'name' => 'Remote'];

        self::assertSame(2, $this->frontendFactory($claims)->registerRemoteUser(2)['uid'] ?? null);
        self::assertSame(2, $this->frontendFactory($claims)->registerRemoteUser(2)['uid'] ?? null);
        self::assertSame([2], $this->identityParents('tx_oauth2_feuser_provider_configuration', 'member'));
        self::assertSame(1, $this->fetchUser('fe_users', 2)['tx_oauth2_client_configs']);
    }

    #[Test]
    public function frontendMissingEmailVerifiedClaimLinksOnlyIfTheProviderIsTrusted(): void
    {
        $claims = ['sub' => 'member', 'email' => 'member@example.org', 'name' => 'Remote'];

        self::assertNull($this->frontendFactory($claims, ['createFrontendUser' => true])->registerRemoteUser(2));
        self::assertSame([], $this->identityParents('tx_oauth2_feuser_provider_configuration', 'member'));
        self::assertSame(2, $this->countRows('fe_users'));

        self::assertSame(2, $this->frontendFactory($claims, ['trustEmailForLinking' => true])->registerRemoteUser(2)['uid'] ?? null);
        self::assertSame(2, $this->frontendFactory($claims, ['trustEmailForLinking' => true])->registerRemoteUser(2)['uid'] ?? null);
        self::assertSame([2], $this->identityParents('tx_oauth2_feuser_provider_configuration', 'member'));
    }

    #[Test]
    public function frontendUserOutsideTheStorageFolderIsIgnored(): void
    {
        $claims = ['sub' => 'other-site', 'username' => 'other-site', 'email' => 'other-site@example.org', 'email_verified' => true, 'name' => 'Remote'];

        self::assertNull($this->frontendFactory($claims)->registerRemoteUser(2));
        self::assertSame([], $this->identityParents('tx_oauth2_feuser_provider_configuration', 'other-site'));

        $created = $this->frontendFactory($claims, ['createFrontendUser' => true])->registerRemoteUser(2);
        self::assertSame(2, $created['pid'] ?? null);
        self::assertNotSame(1, $created['uid'] ?? null);
        self::assertSame([$created['uid']], $this->identityParents('tx_oauth2_feuser_provider_configuration', 'other-site'));
        self::assertSame(0, $this->fetchUser('fe_users', (int)$created['uid'])['disable']);

        // The user of the other folder keeps its own, separate identity
        self::assertSame(1, $this->frontendFactory($claims)->registerRemoteUser(3)['uid'] ?? null);
        self::assertSame([(int)$created['uid'], 1], $this->identityParents('tx_oauth2_feuser_provider_configuration', 'other-site'));
    }

    private function backendFactory(array $claims, array $options = [], bool $linkExistingUsers = true): BackendUserFactory
    {
        $resolver = new GenericResourceResolver($this->backendEvent('mock', $claims), $this->resolverOptions($options));

        return new BackendUserFactory($resolver, 'mock', $this->logger, $this->get(IdentityService::class), $linkExistingUsers);
    }

    private function frontendFactory(array $claims, array $options = []): FrontendUserFactory
    {
        $event = new FrontendUserLookupEvent(
            'mock',
            self::createStub(AbstractProvider::class),
            new AccessToken(['access_token' => 'token']),
            new GenericResourceOwner($claims, 'sub'),
            null,
            null,
            null
        );
        $resolver = new GenericResourceResolver($event, $this->resolverOptions($options));

        return new FrontendUserFactory($resolver, 'mock', ['mock' => $options], $this->logger, $this->get(IdentityService::class));
    }

    private function dispatchBackendLookup(string $providerId, array $claims): BackendUserLookupEvent
    {
        $event = $this->backendEvent($providerId, $claims);
        $listener = new BackendUserLookup($this->logger, GeneralUtility::makeInstance(ExtensionConfiguration::class), $this->get(IdentityService::class));
        $listener($event);

        return $event;
    }

    private function backendEvent(string $providerId, array $claims): BackendUserLookupEvent
    {
        return new BackendUserLookupEvent(
            $providerId,
            self::createStub(AbstractProvider::class),
            new AccessToken(['access_token' => 'token']),
            new GenericResourceOwner($claims, 'sub'),
            null,
            new ServerRequest()
        );
    }

    private function resolverOptions(array $options): ResolverOptions
    {
        return ResolverOptions::createFromExtensionConfiguration(['resolverClassName' => GenericResourceResolver::class] + $options);
    }

    /**
     * @return int[]
     */
    private function identityParents(string $table, string $identifier): array
    {
        $parents = $this->getConnectionPool()->getConnectionForTable($table)
            ->executeQuery('SELECT parentid FROM ' . $table . ' WHERE identifier = ? ORDER BY uid', [$identifier])
            ->fetchFirstColumn();

        return array_map('intval', $parents);
    }

    private function fetchUser(string $table, int $uid): array
    {
        $row = $this->getConnectionPool()->getConnectionForTable($table)
            ->executeQuery('SELECT * FROM ' . $table . ' WHERE uid = ?', [$uid])
            ->fetchAssociative();
        self::assertIsArray($row);

        return array_map(static fn ($value) => is_numeric($value) ? (int)$value : $value, $row);
    }

    private function countRows(string $table): int
    {
        return (int)$this->getConnectionPool()->getConnectionForTable($table)
            ->executeQuery('SELECT COUNT(*) FROM ' . $table)
            ->fetchOne();
    }
}
