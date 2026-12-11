<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class ApiToken extends Model
{
    protected $fillable = [
        'name',
        'token_hash',
        'prefix',
        'can_write',
        'last_used_at',
    ];

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'can_write' => 'boolean',
        ];
    }

    /**
     * Generates a new token record and returns [model, plaintextToken].
     * The plaintext token is only shown once at creation time.
     *
     * @return array{0: self, 1: string}
     */
    public static function issue(string $name, bool $canWrite = false): array
    {
        $plain = 'zk_'.Str::random(40);
        $token = self::create([
            'name' => $name,
            'token_hash' => hash('sha256', $plain),
            'prefix' => substr($plain, 0, 11),
            'can_write' => $canWrite,
        ]);

        return [$token, $plain];
    }

    public static function findByPlaintext(string $plain): ?self
    {
        if ($plain === '') {
            return null;
        }

        return self::where('token_hash', hash('sha256', $plain))->first();
    }
}
