<?php

namespace Xima\XimaOauth2Extended\UserFactory;

use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use Waldhacker\Oauth2Client\Identity\IdentityAlreadyLinkedException;
use Waldhacker\Oauth2Client\Identity\IdentityService;
use Waldhacker\Oauth2Client\Identity\UserScope;
use Xima\XimaOauth2Extended\Exception\UserLinkingDeniedException;
use Xima\XimaOauth2Extended\ResourceResolver\ResourceResolverInterface;
use Xima\XimaOauth2Extended\ResourceResolver\UserGroupResolverInterface;

abstract class AbstractUserFactory
{
    private const SELF_LINKING_HINT = '; the user can link the account in "Manage providers" after a password login';

    /** @var string[]|null */
    protected ?array $remoteGroupIds = null;

    public function __construct(
        protected ResourceResolverInterface $resolver,
        protected string $providerId,
        protected LoggerInterface $logger,
        protected IdentityService $identityService,
        protected bool $linkExistingUsers = true
    ) {
    }

    /** @return string[]|null */
    public function getRemoteGroupIdsCached(): ?array
    {
        if (!$this->resolver instanceof UserGroupResolverInterface) {
            return null;
        }
        if ($this->remoteGroupIds === null) {
            $this->remoteGroupIds = $this->resolver->resolveUserGroups();
        }
        return $this->remoteGroupIds;
    }

    /**
     * Returns the user the remote identity belongs to, or null if a new user may be created.
     *
     * @return array<string, mixed>|null
     * @throws UserLinkingDeniedException
     */
    protected function findExistingUser(UserScope $scope, string $userTable, ?int $storagePid = null): ?array
    {
        $identifier = $this->getRemoteIdentifier();
        if ($this->identityService->isLinked($scope, $this->providerId, $identifier, $storagePid)) {
            $linkedUser = $this->identityService->findUser($scope, $this->providerId, $identifier, $storagePid);
            if ($linkedUser === null) {
                throw new UserLinkingDeniedException('the identity is linked to a disabled user or to more than one user', 1795366001);
            }
            return $linkedUser;
        }

        $matchingUsers = $this->findUsersByUsernameOrEmail($userTable, $storagePid);
        if ($matchingUsers === []) {
            return null;
        }
        if (count($matchingUsers) > 1) {
            throw new UserLinkingDeniedException('more than one user matches the username or email', 1795366002);
        }
        $this->assertUserMayBeLinked($matchingUsers[0]);

        return $matchingUsers[0];
    }

    /**
     * @param array<string, mixed> $user
     * @throws UserLinkingDeniedException
     */
    protected function assertUserMayBeLinked(array $user): void
    {
        if (!$this->linkExistingUsers) {
            throw new UserLinkingDeniedException('linking existing users is disabled' . self::SELF_LINKING_HINT, 1795366003);
        }
        if (!self::isEnabled($user)) {
            throw new UserLinkingDeniedException('the matching user is disabled', 1795366004);
        }
        $claims = $this->resolver->getRemoteUser()->toArray();
        if (!array_key_exists('email_verified', $claims)) {
            if (!$this->resolver->getOptions()->trustEmailForLinking) {
                throw new UserLinkingDeniedException('the IdP sends no email_verified claim and trustEmailForLinking is off for this provider' . self::SELF_LINKING_HINT, 1795366007);
            }
        } elseif (!filter_var($claims['email_verified'], FILTER_VALIDATE_BOOLEAN)) {
            throw new UserLinkingDeniedException('the email address is not verified' . self::SELF_LINKING_HINT, 1795366005);
        }
    }

    /**
     * @param array<string, mixed> $user
     */
    protected static function isEnabled(array $user): bool
    {
        $now = time();
        $starttime = (int)($user['starttime'] ?? 0);
        $endtime = (int)($user['endtime'] ?? 0);

        return !($user['disable'] ?? false)
            && $starttime <= $now
            && ($endtime === 0 || $endtime > $now);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function findUsersByUsernameOrEmail(string $userTable, ?int $storagePid): array
    {
        $constraints = [];
        $username = $this->resolver->getIntendedUsername();
        $email = $this->resolver->getIntendedEmail();
        $qb = $this->getQueryBuilder($userTable);

        if ($username) {
            $constraints[] = $qb->expr()->eq('username', $qb->createNamedParameter($username));
        }
        if ($email) {
            $constraints[] = $qb->expr()->eq('email', $qb->createNamedParameter($email));
        }
        if ($constraints === []) {
            return [];
        }

        $qb->select('*')
            ->from($userTable)
            ->where($qb->expr()->or(...$constraints));
        if ($storagePid !== null) {
            $qb->andWhere($qb->expr()->eq('pid', $qb->createNamedParameter($storagePid, Connection::PARAM_INT)));
        }

        return $qb->executeQuery()->fetchAllAssociative();
    }

    /**
     * Links the remote identity to the user through the identity service of oauth2_client.
     * Returns false, with a warning log entry, if the identity cannot be linked.
     */
    protected function linkIdentity(UserScope $scope, int $userUid): bool
    {
        try {
            $this->identityService->link($scope, $this->providerId, $this->getRemoteIdentifier(), $userUid);
        } catch (IdentityAlreadyLinkedException) {
            $this->logDeniedLogin(new UserLinkingDeniedException('the identity is already linked to another user', 1795366008));
            return false;
        } catch (\Exception $e) {
            // Class and code only: driver messages may echo the query parameters
            $this->logger->warning(sprintf(
                'OAuth2 login of remote user "%s" from provider "%s" failed: the identity could not be linked to user %d (%s, code %d)',
                $this->getRemoteIdentifier(),
                $this->providerId,
                $userUid,
                $e::class,
                $e->getCode()
            ));
            return false;
        }

        return true;
    }

    protected function getRemoteIdentifier(): string
    {
        return (string)$this->resolver->getRemoteUser()->getId();
    }

    protected function logDeniedLogin(UserLinkingDeniedException $exception): void
    {
        $this->logger->warning(sprintf(
            'OAuth2 login of remote user "%s" from provider "%s" denied: %s',
            $this->getRemoteIdentifier(),
            $this->providerId,
            $exception->getMessage()
        ));
    }

    protected function getQueryBuilder(string $tableName): QueryBuilder
    {
        $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable($tableName);
        $qb->getRestrictions()
            ->removeAll()
            ->add(GeneralUtility::makeInstance(DeletedRestriction::class));

        return $qb;
    }
}
