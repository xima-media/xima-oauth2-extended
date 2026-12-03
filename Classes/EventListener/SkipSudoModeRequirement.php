<?php

namespace Xima\XimaOauth2Extended\EventListener;

use TYPO3\CMS\Backend\Security\SudoMode\Event\SudoModeRequiredEvent;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;

class SkipSudoModeRequirement
{
    public function __construct(
        private ExtensionConfiguration $extensionConfiguration,
    ) {
    }

    public function __invoke(SudoModeRequiredEvent $event): void
    {
        // Check if sudo mode is required
        if (!$event->isVerificationRequired()) {
            return;
        }

        // Check if the user has an oAuth2 client configuration
        $hasOauth2ClientConfig = $this->getCurrentUser()->user['tx_oauth2_client_configs'] ?? false;
        if (!$hasOauth2ClientConfig) {
            return;
        }

        // Users can always bypass sudo mode if changing their own password
        $subjects = $event->getClaim()->subjects;
        if (isset($subjects[0]) && $subjects[0]->getSubject() === 'be_users.password.' . $this->getCurrentUser()->getUserId()) {
            $event->setVerificationRequired(false);
            return;
        }

        // Admins can bypass any sudo mode, unless the extension setting turns it off
        $configuration = $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['xima_oauth2_extended'] ?? [];
        if ((bool)($configuration['skipSudoModeForAdmins'] ?? true) && $this->currentUserIsAdmin()) {
            $event->setVerificationRequired(false);
        }
    }

    private function getCurrentUser(): BackendUserAuthentication
    {
        return $GLOBALS['BE_USER'];
    }

    private function currentUserIsAdmin(): bool
    {
        $user = $this->getCurrentUser()->getUserId();

        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('be_users');
        return (bool)$queryBuilder->select('admin')
            ->from('be_users')
            ->where(
                $queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($user, Connection::PARAM_INT))
            )
            ->executeQuery()
            ->fetchOne();
    }
}
