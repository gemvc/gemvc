<?php

declare(strict_types=1);

namespace Gemvc\Http;

use Gemvc\Response\Contracts\ResponseInterface as ResponseContract;

/**
 * Backward-compatible HTTP response contract extending {@see ResponseContract}.
 *
 * New ecosystem response packages should implement {@see ResponseContract} directly
 * (and {@see \Gemvc\Response\Contracts\DocumentableResponseInterface} for auto-documentation).
 */
interface ResponseInterface extends ResponseContract
{
}