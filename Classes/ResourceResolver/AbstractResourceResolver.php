<?php

namespace Xima\XimaOauth2Extended\ResourceResolver;

use League\OAuth2\Client\Provider\ResourceOwnerInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Waldhacker\Oauth2Client\Events\BackendUserLookupEvent;
use Waldhacker\Oauth2Client\Events\FrontendUserLookupEvent;

abstract class AbstractResourceResolver implements ResourceResolverInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;

    public function getRemoteUser(): ResourceOwnerInterface
    {
        return $this->userLookupEvent->getRemoteUser();
    }

    public function getOptions(): ResolverOptions
    {
        return $this->options;
    }

    public function __construct(
        protected readonly FrontendUserLookupEvent|BackendUserLookupEvent $userLookupEvent,
        protected readonly ResolverOptions $options
    ) {
    }

    /**
     * Never pass tokens or claim values as reason.
     */
    protected function logWarning(string $reason): void
    {
        $this->logger?->warning(sprintf(
            'OAuth2 resolver for remote user "%s" from provider "%s": %s',
            $this->getRemoteUser()->getId(),
            $this->userLookupEvent->getProviderId(),
            $reason
        ));
    }
}
