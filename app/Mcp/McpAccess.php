<?php

namespace App\Mcp;

use App\Models\Cliente;
use Illuminate\Auth\Access\AuthorizationException;
use Laravel\Sanctum\NewAccessToken;
use Laravel\Sanctum\PersonalAccessToken;

class McpAccess
{
    public function token(): ?PersonalAccessToken
    {
        // Nunca aceptar la sesión del navegador ni reutilizar un token stdio en HTTP.
        $plain = app()->runningInConsole() && ! request()->attributes->get('catalogo_mcp_http', false)
            ? config('catalogo-mcp.token')
            : request()->bearerToken();

        return is_string($plain) && $plain !== '' ? PersonalAccessToken::findToken($plain) : null;
    }

    public function authorize(string $ability = 'mcp:read', bool $users = false): Cliente
    {
        return $this->authorizeToken($this->token(), $ability, $users);
    }

    /** Same checks as authorize(), for a token found some other way (signed upload links). */
    public function authorizeToken(?PersonalAccessToken $token, string $ability = 'mcp:read', bool $users = false): Cliente
    {
        $user = $token?->tokenable;

        if (! $token || ($token->expires_at && $token->expires_at->isPast())
            || ! $user instanceof Cliente || $user->trashed() || $user->role !== 'admin'
            || ! $token->can('mcp:read') || ! $token->can($ability)
            || ($users && ! $token->can('mcp:users'))) {
            throw new AuthorizationException('La credencial MCP no tiene acceso a esta operación.');
        }

        return $user;
    }

    /** Abilities for a new credential. Read-only can't be combined with deletions. */
    public static function abilities(bool $readOnly = false, bool $delete = false, bool $users = false): array
    {
        return array_values(array_filter([
            'mcp:read',
            $readOnly ? null : 'mcp:write',
            $delete ? 'mcp:delete' : null,
            $users ? 'mcp:users' : null,
        ]));
    }

    public static function createToken(Cliente $admin, string $name, int $days, array $abilities): NewAccessToken
    {
        return $admin->createToken($name, $abilities, now()->addDays($days));
    }
}
