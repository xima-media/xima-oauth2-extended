<?php

namespace Xima\XimaOauth2Extended\ResourceResolver;

use TYPO3\CMS\Core\Utility\GeneralUtility;

class AuthentikResourceResolver extends GenericResourceResolver implements ProfileImageResolverInterface, UserGroupResolverInterface
{
    public function updateBackendUser(array &$beUser): void
    {
        $remoteUser = $this->getRemoteUser()->toArray();

        if (!$beUser['username'] && $remoteUser['email']) {
            $beUser['username'] = strtolower($remoteUser['email']);
        }

        if ($remoteUser['email']) {
            $beUser['email'] = strtolower($remoteUser['email']);
        }

        if (!$beUser['realName']) {
            $beUser['realName'] = $remoteUser['name'];
        }
    }

    public function resolveProfileImage(): ?string
    {
        $remoteUser = $this->getRemoteUser()->toArray();

        if (!isset($remoteUser['avatar']) || !$remoteUser['avatar']) {
            return null;
        }

        $base64Parts = GeneralUtility::trimExplode(',', $remoteUser['avatar']);

        return base64_decode($base64Parts[1]) ?: null;
    }

    public function updateFrontendUser(array &$feUser): void
    {
        $remoteUser = $this->getRemoteUser()->toArray();

        if (!$feUser['username'] && $remoteUser['email']) {
            $feUser['username'] = strtolower($remoteUser['email']);
        }

        if ($remoteUser['email']) {
            $feUser['email'] = strtolower($remoteUser['email']);
        }

        if (!$feUser['name']) {
            $feUser['name'] = $remoteUser['name'];
        }
    }

    /**
     * Group names from the groups claim, only if the provider opts in with `enableGroupsClaim`.
     */
    public function resolveUserGroups(): ?array
    {
        if (!$this->options->enableGroupsClaim) {
            return null;
        }

        $claims = $this->getRemoteUser()->toArray();
        if (!array_key_exists($this->options->groupsClaim, $claims)) {
            return null;
        }

        $groups = $claims[$this->options->groupsClaim];
        // An empty name would match every group without oauth2_id
        if (!is_array($groups) || !array_is_list($groups) || array_filter($groups, static fn (mixed $group): bool => !is_string($group) || $group === '') !== []) {
            $this->logWarning(sprintf('the "%s" claim is not a list of group names, so no groups are mapped', $this->options->groupsClaim));
            return null;
        }

        return $groups;
    }
}
