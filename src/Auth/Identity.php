<?php

declare(strict_types=1);

namespace bapersbw\Auth;

use JsonSerializable;

/**
 * An authenticated principal, independent of how it was authenticated.
 *
 * `type` distinguishes the two surfaces of the system:
 *   - "user"   — a human, authenticated outward via SAML or LDAP (session);
 *   - "client" — a calling service, authenticated inward via OAuth2 (token).
 *
 * `scopes` are the OAuth2 scopes of the token the request came with, already
 * cut down to what its client is allowed now (see TokenStore::validate());
 * null for an identity that did not come from a token (the login session).
 *
 * It is a plain value object so it can be stored in the session (via
 * {@see toArray()}) or returned as JSON (a reduced view, see jsonSerialize()).
 */
final class Identity implements JsonSerializable
{
    public const TYPE_USER = 'user';
    public const TYPE_CLIENT = 'client';

    /**
     * @param list<string>         $roles
     * @param array<string, mixed> $attributes Raw provider attributes.
     * @param list<string>|null    $scopes     Token scopes; null = not from a token.
     */
    public function __construct(
        public readonly string $id,
        public readonly string $type = self::TYPE_USER,
        public readonly ?string $displayName = null,
        public readonly array $roles = [],
        public readonly array $attributes = [],
        public readonly ?string $provider = null,
        public readonly ?array $scopes = null,
    ) {
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes ?? [], true);
    }

    /** @param list<string> $scopes */
    public function withScopes(array $scopes): self
    {
        return new self(
            id: $this->id,
            type: $this->type,
            displayName: $this->displayName,
            roles: $this->roles,
            attributes: $this->attributes,
            provider: $this->provider,
            scopes: $scopes,
        );
    }

    public function hasRole(string $role): bool
    {
        return in_array($role, $this->roles, true);
    }

    /** @param list<string> $roles */
    public function withRoles(array $roles): self
    {
        return new self(
            id: $this->id,
            type: $this->type,
            displayName: $this->displayName,
            roles: $roles,
            attributes: $this->attributes,
            provider: $this->provider,
            scopes: $this->scopes,
        );
    }

    /** First value of a (possibly multi-valued) attribute. */
    public function attribute(string $name, mixed $default = null): mixed
    {
        $value = $this->attributes[$name] ?? $default;

        return is_array($value) ? ($value[0] ?? $default) : $value;
    }

    /**
     * What is stored (session, token principal). Scopes are left out: they
     * belong to the token, which stores them in its own column.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'display_name' => $this->displayName,
            'roles' => $this->roles,
            'attributes' => $this->attributes,
            'provider' => $this->provider,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            id: (string) $data['id'],
            type: (string) ($data['type'] ?? self::TYPE_USER),
            displayName: $data['display_name'] ?? null,
            roles: $data['roles'] ?? [],
            attributes: $data['attributes'] ?? [],
            provider: $data['provider'] ?? null,
        );
    }

    /**
     * The JSON form is what callers see (whoami, the login response), so it
     * leaves out the raw directory attributes (DN, mail, group DNs, …): data
     * minimisation, BSI CON.10.A7. Storage uses {@see toArray()}.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'display_name' => $this->displayName,
            'roles' => $this->roles,
            'provider' => $this->provider,
        ] + ($this->scopes !== null ? ['scopes' => $this->scopes] : []);
    }
}
