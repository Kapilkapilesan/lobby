<?php

namespace App\Services;

class TenantContext
{
    private string $branchConnection = 'branch';
    private string $companyConnection = 'company';

    public function setBranchConnection(string $name): void
    {
        $this->branchConnection = $name;
    }

    public function getBranchConnection(): string
    {
        return $this->branchConnection;
    }

    public function setCompanyConnection(string $name): void
    {
        $this->companyConnection = $name;
    }

    public function getCompanyConnection(): string
    {
        return $this->companyConnection;
    }
}
