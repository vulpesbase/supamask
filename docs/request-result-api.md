# Request result API

`Supamask::boot()` remains the enforcement-only entry point and keeps its `void` return type. Applications that need the request context may call `Supamask::bootWithResult()` instead:

```php
use Supamask\Core\Decision;
use Supamask\Supamask;

$result = Supamask::bootWithResult($config, $blockRecordStore);

if ($result->isTrustedRouteBypassed()) {
    // Supamask deliberately skipped this exact configured route.
    // Continue with the application's own authentication and authorization.
} else {
    $clientIp = $result->clientIp();
    $decision = $result->decision(); // Decision::ALLOW when this call returns normally.
    $assessment = $result->ipIntelligence(); // IpIntelligenceResult|null
}
```

`bootWithResult(array $config = [], ?BlockRecordStoreInterface $blockRecordStore = null): RequestResult` returns only when application processing may continue. A normal return contains `Decision::ALLOW`, the valid IPv4 or IPv6 address resolved once by `ClientIpResolver` (or `null` when no valid address is available), and the optional provider-neutral `IpIntelligenceResult` already produced during the security pipeline. An ALLOW result with a null IP means the pipeline ran without a valid client address; it is distinct from the trusted-route bypass result. Reading the result performs no additional IP resolution or intelligence lookup. The intelligence object exposes its IP, ASN, organization, and boolean reputation flags; it does not expose provider configuration or credentials.

Client-IP resolution and reputation are separate. The returned IP is determined by the direct peer and configured trusted-proxy rules. Intelligence is nullable and does not determine whether an IP was resolved. A poor reputation does not make the client IP itself untrusted.

On an exact trusted-route match, the result has `isTrustedRouteBypassed() === true`, `decision() === null`, `clientIp() === null`, and `ipIntelligence() === null`. No request context is fabricated and no pipeline checks are claimed. The application continues after the call and remains responsible for its own route authentication.

For DENY and CHALLENGE, `bootWithResult()` sends the existing response and terminates the request through `Response::send()`. It does not return an ALLOW context or let application code after the call run. Existing callers may continue using `Supamask::boot($config)` or `Supamask::boot($config, $store)` without consuming a result.
