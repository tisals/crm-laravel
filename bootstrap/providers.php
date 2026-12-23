<?php

use App\Empresas\Providers\EmpresasServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\DatabaseGuardServiceProvider;

return [
    AppServiceProvider::class,
    EmpresasServiceProvider::class,
    DatabaseGuardServiceProvider::class,
];
