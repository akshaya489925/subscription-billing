<?php

namespace App\Http\Controllers\Management;

use App\Http\Controllers\Controller;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

abstract class ManagementController extends Controller
{
    protected function saveUnique(Closure $write, string $field, string $message): mixed
    {
        try {
            return $write();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }
}
