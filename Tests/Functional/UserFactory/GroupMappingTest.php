<?php

declare(strict_types=1);

namespace Xima\XimaOauth2Extended\Tests\Functional\UserFactory;

use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Provider\GenericResourceOwner;
use League\OAuth2\Client\Token\AccessToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use Waldhacker\Oauth2Client\Events\BackendUserLookupEvent;
use Waldhacker\Oauth2Client\Identity\IdentityService;
use Xima\XimaOauth2Extended\ResourceResolver\AuthentikResourceResolver;
use Xima\XimaOauth2Extended\ResourceResolver\ResolverOptions;
use Xima\XimaOauth2Extended\Tests\Functional\InMemoryLogger;
use Xima\XimaOauth2Extended\UserFactory\BackendUserFactory;

final class GroupMappingTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = [
        'setup',
    ];

    protected array $testExtensionsToLoad = [
        'co-stack/typo3-oauth2-client',
        'xima/xima-oauth2-extended',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/Fixtures/groups.csv');
    }

    #[Test]
    public function groupsClaimChangesNothingWithoutOptIn(): void
    {
        $factory = $this->factory(['groups' => ['typo3-admins']], ['defaultBackendAdminGroups' => 'typo3-admins']);

        $user = $factory->updateTypo3User($this->fetchUser(1));

        self::assertSame(['usergroup' => '1,2', 'admin' => 0], $this->groupsAndAdmin($user));
        self::assertSame(['usergroup' => '1,2', 'admin' => 0], $this->groupsAndAdmin($this->fetchUser(1)));
    }

    /**
     * @return iterable<string, array{list<string>, string, int}>
     */
    public static function optedInGroupsDataProvider(): iterable
    {
        yield 'mapped editor group' => [['typo3-editors'], '1,2', 0];
        yield 'mapped admin group' => [['typo3-admins'], '1,3', 1];
        yield 'unmapped group' => [['unmapped'], '1', 0];
        yield 'no groups' => [[], '1', 0];
        yield 'empty group name' => [[''], '1,2', 0];
    }

    /**
     * @param list<string> $groups
     */
    #[Test]
    #[DataProvider('optedInGroupsDataProvider')]
    public function optedInGroupsClaimMapsGroupsAtLogin(array $groups, string $expectedGroups, int $expectedAdmin): void
    {
        $factory = $this->factory(['groups' => $groups], ['enableGroupsClaim' => true, 'defaultBackendAdminGroups' => 'typo3-admins']);

        $factory->updateTypo3User($this->fetchUser(1));

        self::assertSame(['usergroup' => $expectedGroups, 'admin' => $expectedAdmin], $this->groupsAndAdmin($this->fetchUser(1)));
    }

    #[Test]
    public function requiredGroupIsNotMetWithoutOptInEvenIfTheClaimHasOne(): void
    {
        $options = ['createBackendUser' => true, 'requireBackendUsergroup' => true];

        self::assertNull($this->factory(['sub' => 'new', 'groups' => ['typo3-editors']], $options)->registerRemoteUser());
        self::assertSame(1, $this->countBackendUsers());
    }

    /**
     * @return iterable<string, array{list<string>, bool}>
     */
    public static function requiredGroupDataProvider(): iterable
    {
        yield 'mapped group' => [['typo3-editors'], true];
        yield 'unmapped group' => [['unmapped'], false];
        yield 'no groups' => [[], false];
    }

    /**
     * @param list<string> $groups
     */
    #[Test]
    #[DataProvider('requiredGroupDataProvider')]
    public function requiredGroupIsCheckedAgainstTheOptedInClaim(array $groups, bool $created): void
    {
        $options = ['createBackendUser' => true, 'requireBackendUsergroup' => true, 'enableGroupsClaim' => true];

        $user = $this->factory(['sub' => 'new', 'groups' => $groups], $options)->registerRemoteUser();

        self::assertSame($created, $user !== null);
        self::assertSame($created ? 2 : 1, $this->countBackendUsers());
    }

    private function factory(array $claims, array $options): BackendUserFactory
    {
        $event = new BackendUserLookupEvent(
            'authentik',
            self::createStub(AbstractProvider::class),
            new AccessToken(['access_token' => 'token']),
            new GenericResourceOwner($claims + ['sub' => 'grouped', 'email' => 'remote@example.org', 'name' => 'Remote'], 'sub'),
            null,
            new ServerRequest()
        );
        $resolver = new AuthentikResourceResolver(
            $event,
            ResolverOptions::createFromExtensionConfiguration(['resolverClassName' => AuthentikResourceResolver::class] + $options)
        );

        return new BackendUserFactory($resolver, 'authentik', new InMemoryLogger(), $this->get(IdentityService::class));
    }

    private function fetchUser(int $uid): array
    {
        $row = $this->getConnectionPool()->getConnectionForTable('be_users')
            ->executeQuery('SELECT * FROM be_users WHERE uid = ?', [$uid])
            ->fetchAssociative();
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @return array{usergroup: string, admin: int}
     */
    private function groupsAndAdmin(array $user): array
    {
        return ['usergroup' => (string)$user['usergroup'], 'admin' => (int)$user['admin']];
    }

    private function countBackendUsers(): int
    {
        return (int)$this->getConnectionPool()->getConnectionForTable('be_users')
            ->executeQuery('SELECT COUNT(*) FROM be_users')
            ->fetchOne();
    }
}
