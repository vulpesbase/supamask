<?php

namespace Supamask;

use Supamask\Core\Decision;
use Supamask\Security\IpIntelligence\IpIntelligenceResult;

/** Immutable, request-scoped information available when the application may continue. */
final class RequestResult
{
    private function __construct(
        private ?string $clientIp,
        private ?Decision $decision,
        private ?IpIntelligenceResult $ipIntelligence,
        private bool $trustedRouteBypassed,
    ) {
    }

    /** @internal Constructed from the Context used by the security pipeline. */
    public static function allowed(?string $clientIp, ?IpIntelligenceResult $ipIntelligence): self
    {
        if ($clientIp !== null && filter_var($clientIp, FILTER_VALIDATE_IP) === false) {
            $clientIp = null;
        }

        return new self($clientIp, Decision::ALLOW, $ipIntelligence, false);
    }

    /** @internal A trusted-route bypass intentionally contains no vetted request data. */
    public static function trustedRouteBypass(): self
    {
        return new self(null, null, null, true);
    }

    /** The client IP resolved once by Supamask's ClientIpResolver, or null when unavailable. */
    public function clientIp(): ?string
    {
        return $this->clientIp;
    }

    /** The security decision when the pipeline ran; null for trusted-route bypass. */
    public function decision(): ?Decision
    {
        return $this->decision;
    }

    /** Optional provider-neutral assessment already obtained by the pipeline. */
    public function ipIntelligence(): ?IpIntelligenceResult
    {
        return $this->ipIntelligence;
    }

    /** True only when the exact configured trusted route skipped the pipeline. */
    public function isTrustedRouteBypassed(): bool
    {
        return $this->trustedRouteBypassed;
    }
}
