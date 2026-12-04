<?php

namespace Supamask\Core;

use Supamask\Http\Response;
use Supamask\RequestResult;

/** @internal Carries an enforcement response or the context for an application-allowed request. */
final class KernelResult
{
    public function __construct(
        private ?Response $response,
        private ?RequestResult $requestResult,
    ) {
    }

    public function response(): ?Response
    {
        return $this->response;
    }

    public function requestResult(): ?RequestResult
    {
        return $this->requestResult;
    }
}
