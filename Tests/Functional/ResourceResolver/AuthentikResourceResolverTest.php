<?php

declare(strict_types=1);

namespace Xima\XimaOauth2Extended\Tests\Functional\ResourceResolver;

use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Provider\GenericResourceOwner;
use League\OAuth2\Client\Token\AccessToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Http\ServerRequest;
use Waldhacker\Oauth2Client\Events\BackendUserLookupEvent;
use Xima\XimaOauth2Extended\ResourceResolver\AuthentikResourceResolver;
use Xima\XimaOauth2Extended\ResourceResolver\ResolverOptions;
use Xima\XimaOauth2Extended\Tests\Functional\InMemoryLogger;

final class AuthentikResourceResolverTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, list<string>|null}>
     */
    public static function groupsDataProvider(): iterable
    {
        $groups = ['groups' => ['typo3-editors', 'typo3-admins']];

        yield 'flag missing, claim present' => [[], $groups, null];
        yield 'flag false, claim present' => [['enableGroupsClaim' => false], $groups, null];
        yield 'flag as string "true"' => [['enableGroupsClaim' => 'true'], $groups, null];
        yield 'flag as integer 1' => [['enableGroupsClaim' => 1], $groups, null];
        yield 'enabled, claim present' => [['enableGroupsClaim' => true], $groups, ['typo3-editors', 'typo3-admins']];
        yield 'enabled, claim missing' => [['enableGroupsClaim' => true], [], null];
        yield 'enabled, empty list' => [['enableGroupsClaim' => true], ['groups' => []], []];
        yield 'enabled, custom claim' => [
            ['enableGroupsClaim' => true, 'groupsClaim' => 'roles'],
            ['groups' => ['typo3-admins'], 'roles' => ['typo3-editors']],
            ['typo3-editors'],
        ];
        yield 'enabled, empty claim name falls back to groups' => [['enableGroupsClaim' => true, 'groupsClaim' => ''], $groups, ['typo3-editors', 'typo3-admins']];
        yield 'enabled, custom claim missing' => [['enableGroupsClaim' => true, 'groupsClaim' => 'roles'], $groups, null];
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $claims
     * @param list<string>|null $expected
     */
    #[Test]
    #[DataProvider('groupsDataProvider')]
    public function groupsClaimIsOnlyReadWhenEnabled(array $options, array $claims, ?array $expected): void
    {
        $logger = new InMemoryLogger();

        self::assertSame($expected, $this->resolver($options, $claims, $logger)->resolveUserGroups());
        self::assertSame([], $logger->records);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function malformedGroupsClaimDataProvider(): iterable
    {
        yield 'string' => ['typo3-admins'];
        yield 'map' => [['admin' => 'typo3-admins']];
        yield 'list with a number' => [['typo3-editors', 1]];
        yield 'list with an empty name' => [['typo3-editors', '']];
        yield 'list with a nested list' => [[['typo3-admins']]];
        yield 'null' => [null];
    }

    #[Test]
    #[DataProvider('malformedGroupsClaimDataProvider')]
    public function malformedGroupsClaimMapsNoGroupsAndLogsAWarning(mixed $claim): void
    {
        $logger = new InMemoryLogger();

        self::assertNull($this->resolver(['enableGroupsClaim' => true], ['groups' => $claim], $logger)->resolveUserGroups());
        self::assertSame(
            'OAuth2 resolver for remote user "remote" from provider "authentik": the "groups" claim is not a list of group names, so no groups are mapped',
            $logger->messages()
        );
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $claims
     */
    private function resolver(array $options, array $claims, InMemoryLogger $logger): AuthentikResourceResolver
    {
        $event = new BackendUserLookupEvent(
            'authentik',
            self::createStub(AbstractProvider::class),
            new AccessToken(['access_token' => 'token']),
            new GenericResourceOwner(['sub' => 'remote', 'email' => 'remote@example.org'] + $claims, 'sub'),
            null,
            new ServerRequest()
        );
        $resolver = new AuthentikResourceResolver(
            $event,
            ResolverOptions::createFromExtensionConfiguration(['resolverClassName' => AuthentikResourceResolver::class] + $options)
        );
        $resolver->setLogger($logger);

        return $resolver;
    }
}
