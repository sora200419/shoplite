<?php

namespace App\Enums;

/**
 * A user's role. Stored as a string in users.role; new users are always customers.
 * Only `php artisan shoplite:make-admin {email}` turns a user into an admin (and
 * `shoplite:demo`, which runs only locally, creates a demo admin).
 */
enum Role: string
{
    case Customer = 'customer';
    case Admin = 'admin';
}
