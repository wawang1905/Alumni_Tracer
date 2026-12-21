<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

class Roles extends BaseConfig
{
    /**
     * Canonical roles that can access the developer console.
     *
     * @var list<string>
     */
    public array $developerRoles = ['developer'];

    /**
     * Canonical roles that access the Head Admin / Staff console.
     *
     * @var list<string>
     */
    public array $staffRoles = ['head_admin'];

    /**
     * Canonical roles for college/department coordinators.
     *
     * @var list<string>
     */
    public array $coordinatorRoles = ['coordinator'];

    /**
     * Default role assigned during alumni signup.
     */
    public string $defaultRole = 'alumni';
}
