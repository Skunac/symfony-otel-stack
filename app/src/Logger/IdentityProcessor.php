<?php

namespace App\Logger;

use App\RequestContext\RequestIdentity;
use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;

/**
 * Stamps every log record with the request identity. The OTel Monolog handler maps
 * `extra` entries to log-record attributes (top-level when OTEL_PHP_MONOLOG_ATTRIB_MODE=otel),
 * so these match the span attribute names exactly.
 */
#[AsMonologProcessor]
final readonly class IdentityProcessor
{
    public function __construct(private RequestIdentity $identity)
    {
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        $record->extra['enduser.id'] = $this->identity->getUserId();
        $record->extra['company.id'] = $this->identity->getCompanyId();

        return $record;
    }
}
