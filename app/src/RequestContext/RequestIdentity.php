<?php

namespace App\RequestContext;


final class RequestIdentity
{
    private ?string $userId = null;
    private ?string $companyId = null;

    public function set(?string $userId, ?string $companyId): void
    {
        $this->userId = $userId;
        $this->companyId = $companyId;
    }

    public function getUserId(): string
    {
        return $this->userId ?? 'unknown';
    }

    public function getCompanyId(): string
    {
        return $this->companyId ?? 'unknown';
    }
}
