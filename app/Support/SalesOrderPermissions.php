<?php

namespace App\Support;

final class SalesOrderPermissions
{
    public const DEFAULTS = [
        'sales_orders.view',
        'sales_orders.create',
        'sales_orders.print',
        'sales_orders.convert',
        'sales_orders.cancel',
    ];
}
