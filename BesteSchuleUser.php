<?php

namespace SocialiteProviders\BesteSchule;

use SocialiteProviders\Manager\OAuth2\User;

/**
 * A person signed in with OpenID Connect. The `id` is the permanent account id (`sub`).
 */
class BesteSchuleUser extends User
{
    /**
     * Whether beste.schule has confirmed the email address. Missing data counts as unconfirmed.
     */
    public bool $email_verified = false;

    /**
     * The role at the active school, such as `teacher` or `student`.
     */
    public ?string $role = null;

    /**
     * The active school. `customer` is only true when beste.schule says so.
     *
     * @var array{id: int, name: ?string, customer: bool}|null
     */
    public ?array $school = null;
}
