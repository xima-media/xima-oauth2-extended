<?php

declare(strict_types=1);

namespace Xima\XimaOauth2Extended\Tests\Functional\ResourceResolver;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Provider\GenericResourceOwner;
use League\OAuth2\Client\Token\AccessToken;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use Waldhacker\Oauth2Client\Events\BackendUserLookupEvent;
use Xima\XimaOauth2Extended\ResourceResolver\MicrosoftResourceResolver;
use Xima\XimaOauth2Extended\ResourceResolver\ResolverOptions;
use Xima\XimaOauth2Extended\Tests\Functional\InMemoryLogger;

final class MicrosoftResourceResolverTest extends TestCase
{
    private const ACCESS_TOKEN = 'secret-access-token';

    protected function tearDown(): void
    {
        GeneralUtility::purgeInstances();
        parent::tearDown();
    }

    #[Test]
    public function failedGroupRequestIsLoggedWithoutCredentials(): void
    {
        $logger = new InMemoryLogger();
        $this->failNextGraphRequest();

        self::assertNull($this->resolver($logger)->resolveUserGroups());
        self::assertSame(
            'OAuth2 resolver for remote user "remote" from provider "entra": group membership request failed (GuzzleHttp\Exception\ConnectException, code 0)',
            $logger->messages()
        );
        self::assertStringNotContainsString(self::ACCESS_TOKEN, $logger->messages());
    }

    #[Test]
    public function failedProfileImageRequestIsLoggedWithoutCredentials(): void
    {
        $logger = new InMemoryLogger();
        $this->failNextGraphRequest();

        self::assertNull($this->resolver($logger)->resolveProfileImage());
        self::assertSame(
            'OAuth2 resolver for remote user "remote" from provider "entra": profile image request failed (GuzzleHttp\Exception\ConnectException, code 0)',
            $logger->messages()
        );
        self::assertStringNotContainsString(self::ACCESS_TOKEN, $logger->messages());
        self::assertStringNotContainsString('remote@example.org', $logger->messages());
    }

    private function failNextGraphRequest(): void
    {
        $requestFactory = $this->createMock(RequestFactory::class);
        $requestFactory->expects(self::once())->method('request')->willReturnCallback(
            static function (string $uri, string $method, array $options): never {
                throw new ConnectException('Could not reach ' . $uri . ' with ' . $options['headers']['Authorization'], new Request($method, $uri));
            }
        );
        GeneralUtility::addInstance(RequestFactory::class, $requestFactory);
    }

    private function resolver(InMemoryLogger $logger): MicrosoftResourceResolver
    {
        $event = new BackendUserLookupEvent(
            'entra',
            self::createStub(AbstractProvider::class),
            new AccessToken(['access_token' => self::ACCESS_TOKEN]),
            new GenericResourceOwner(['sub' => 'remote', 'email' => 'remote@example.org', 'picture' => 'https://graph.microsoft.com/v1.0/me/photo/$value'], 'sub'),
            null,
            new ServerRequest()
        );
        $resolver = new MicrosoftResourceResolver(
            $event,
            ResolverOptions::createFromExtensionConfiguration(['resolverClassName' => MicrosoftResourceResolver::class])
        );
        $resolver->setLogger($logger);

        return $resolver;
    }
}
