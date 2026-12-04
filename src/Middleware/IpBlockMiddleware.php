<?php

namespace Supamask\Middleware;

use Supamask\Contracts\BlocklistInterface;
use Supamask\Contracts\MiddlewareInterface;
use Supamask\Core\Context;
use Supamask\Core\Decision;
use Supamask\Security\AntiRed;
use Supamask\Security\BlockRecordStoreException;
use Supamask\Security\CustomBlocklist;

class IpBlockMiddleware implements MiddlewareInterface
{
    public function __construct(
        private AntiRed $antiRed,
        private CustomBlocklist $customBlocklist,
        private ?BlocklistInterface $persistentBlocklist = null,
    ) {
    }

    public function handle(Context $context): Decision
    {
        $ip = $context->request()->ip();

        if ($this->antiRed->contains($ip)) {
            $context->setDecisionReason('blocked_ip_antired');
            return Decision::DENY;
        }

        if ($this->customBlocklist->contains($ip)) {
            $context->setDecisionReason('blocked_ip');
            return Decision::DENY;
        }

        if ($this->persistentBlocklist !== null) {
            try {
                if ($this->persistentBlocklist->contains($ip)) {
                    $context->setDecisionReason('blocked_ip_persistent');
                    return Decision::DENY;
                }
            } catch (BlockRecordStoreException) {
                // A configured persistent blocklist cannot be evaluated. Deny
                // without exposing storage paths or internal exception details.
                $context->setDecisionReason('block_store_unavailable');
                return Decision::DENY;
            }
        }

        return Decision::ALLOW;
    }
}
