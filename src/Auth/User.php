<?php

declare(strict_types=1);

namespace Lapis\Auth;

use Tempest\Auth\Authentication\Authenticatable;
use Tempest\Database\IsDatabaseModel;
use Tempest\Database\PrimaryKey;
use Tempest\Database\Table;
use Tempest\Mapper\Hidden;

/**
 * An editor or admin account: a Tempest model of the users table, the one
 * Tempest's SessionAuthenticator keeps signed in. The properties are the
 * table's columns (Lapis's migrations make them, hence the snake_case).
 *
 * @internal Sites and plugins reach accounts through Lapis\Auth\Auth.
 */
// Tempest fills a model's properties when it loads one: no constructor, as in Tempest's own models.
// @mago-expect analysis:missing-constructor
#[Table('users')]
final class User implements Authenticatable
{
    use IsDatabaseModel;

    /** Set by Tempest when the record is loaded or created. */
    public PrimaryKey $id;

    /** Stored in lower case; the sign-in compares without case too. */
    public string $email = '';

    /** May be empty: see displayName(). */
    public string $name = '';

    /** The hash (Tempest's PasswordHasher); never in an array or JSON of the model. */
    #[Hidden]
    public string $password = '';

    /**
     * The role as stored; role() gives the enum. A string, not a Role property: an
     * unknown value reads as an editor (the least rights), as it always did.
     */
    public string $role = 'editor';

    /** When the account was disabled; a disabled account cannot sign in. */
    // @mago-expect lint:property-name the users table's column, which Tempest's model maps by name.
    public ?string $disabled_at = null;

    /** Unix time of the last password change or "sign out everywhere": older sessions are signed out. */
    // @mago-expect lint:property-name the users table's column, which Tempest's model maps by name.
    public ?int $password_changed_at = null;

    /** UTC, Y-m-d H:i:s. */
    // @mago-expect lint:property-name the users table's column, which Tempest's model maps by name.
    public ?string $last_login_at = null;

    /** UTC, Y-m-d H:i:s. */
    // @mago-expect lint:property-name the users table's column, which Tempest's model maps by name.
    public string $created_at = '';

    /** The role, Role::Editor for anything unknown. */
    public function role(): Role
    {
        return Role::tryFrom($this->role) ?? Role::Editor;
    }

    /** The name shown in the editor: the e-mail address when there is none. */
    public function displayName(): string
    {
        return '' === $this->name ? $this->email : $this->name;
    }
}
