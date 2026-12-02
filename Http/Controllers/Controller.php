<?php

namespace App\Http\Controllers;

abstract class Controller
{
    /**
     * Returns the name of the currently active branch DB connection
     * so it can be used in Rule::exists() for branch-table validation.
     */
    protected function branchConn(): string
    {
        return app(\App\Services\TenantContext::class)->getBranchConnection();
    }
}
