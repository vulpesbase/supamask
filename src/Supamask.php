<?php

namespace Supamask;

use Supamask\Contracts\BlockRecordStoreInterface;
use Supamask\Http\Request;
use Supamask\Core\Kernel;
use Supamask\Core\Config;
use Supamask\Routing\TrustedRouteMatcher;
use LogicException;
use Supamask\RequestResult;

class Supamask
{
    public static function boot(array $config = [], ?BlockRecordStoreInterface $blockRecordStore = null): void
    {
        self::bootWithResult($config, $blockRecordStore);
    }

    /**
     * Enforce the current request and return its context only when the application may continue.
     * DENY and CHALLENGE responses are sent and terminate the request as they do in boot().
     */
    public static function bootWithResult(
        array $config = [],
        ?BlockRecordStoreInterface $blockRecordStore = null,
    ): RequestResult {
        $configuration = new Config($config);
        $request = new Request();
        if ((new TrustedRouteMatcher($configuration->get('trusted_routes', [])))->matches($request)) {
            // Returning this bypass result lets the consuming application
            // continue processing the untouched request after bootWithResult(). This is
            // only a Supamask pipeline bypass, not caller authentication.
            return RequestResult::trustedRouteBypass();
        }

        $kernel = new Kernel(
            $configuration,
            null,
            null,
            null,
            null,
            $blockRecordStore,
        );

        $result = $kernel->handleWithResult($request);
        $response = $result->response();

        if ($response !== null) {
            $response->send();
        }

        $requestResult = $result->requestResult();
        if ($requestResult === null) {
            throw new LogicException('Supamask did not produce a request result for an allowed request.');
        }

        return $requestResult;
    }
}
