# Modules

A module lives in `modules/<name>/` and can have:

```
modules/<name>/
  functions.php   functions with the module's prefix, loaded by the bootstrap on every request
  index.php       pages: receives every request under /<name> (the front controller's switch)
  views/          the module's views
  migrations/     the module's migrations, NNNN_description.sql (D20)
```

The project's modules are listed in `bootstrap.php`, in dependency order (D24):

```php
const PEIRCE_MODULES = ['auth'];
```

The bootstrap requires the `functions.php` of each module in this order, and `peirce migrate` applies
the core migrations first, then those of each module in the same order. The front controller's switch has its own
explicit `case` lines (D5): a module with pages gets one, and the list never comes from the URL.
`peirce new` writes both for the modules it copies (D18).

## auth

Authentication and authorization (D23). The functions are in `modules/auth/functions.php`, so they are loaded
in every request of a project that has the module, whatever page is running. The session only remembers the id of the logged-in user: the page reads the user
(and their role) from the database on every request, so a role change or a disabled account takes effect at once.

```php
// Login page, POST: the password is always verified, even for an unknown email (same duration).
$user = db_one('SELECT id, password_hash FROM users WHERE email = ?', [$email]);
if (auth_password_verify($password, $user['password_hash'] ?? null)) {
    if (auth_password_needs_rehash($user['password_hash'])) {
        db_run('UPDATE users SET password_hash = ? WHERE id = ?', [auth_password_hash($password), $user['id']]);
    }
    auth_login($g_session, $user['id']);
    http_redirect('/dashboard');
}

// A reserved page.
const POLICY = ['admin' => ['posts.edit', 'posts.delete'], 'editor' => ['posts.edit']];

$userId = auth_require($g_session);                 // anonymous → 303 to /login
$role = db_value('SELECT role FROM users WHERE id = ?', [$userId]);
auth_can(POLICY, $role, 'posts.edit') || auth_deny(); // otherwise 403
```

### `auth_password_hash(string $password): string`

Argon2id hash with explicit parameters (`AUTH_ARGON2_OPTIONS`: 64 MiB, 4 passes, 1 thread), to store in the database.

### `auth_password_verify(string $password, ?string $hash): bool`

`true` if the password matches. Pass `null` when the user does not exist: a dummy hash with the same parameters
is verified anyway, so the response time does not reveal which accounts exist, and the result is `false`.

### `auth_password_needs_rehash(string $hash): bool`

`true` if the hash was made with other parameters or another algorithm: after a successful login, store a new hash.

### `auth_login(array &$session, int $userId): void`

Calls `sess_regenerate()` (new token, against session fixation; the CSRF token is dropped too)
and stores the user id in the session. Call it only after verifying the password.

### `auth_logout(array &$session): void`

Deletes the session and clears its cookie (`sess_destroy()`).

### `auth_user_id(array $session): ?int`

Id of the logged-in user, or `null` for an anonymous visitor.

### `auth_require(array $session, string $loginPath = '/login'): int`

Id of the logged-in user. An anonymous visitor is redirected to `$loginPath` (`http_redirect()`, so `HX-Location` for htmx)
and the page stops. Put it at the top of every page that needs a login.

### `auth_can(array $policy, ?string $role, string $permission): bool`

`true` only if `$policy` (role => list of permissions) gives `$role` the permission.
Deny by default: no role, an unknown role or a permission not listed is `false`.
Checks that depend on the data, such as ownership, are plain conditions in the page:
`$post['author_id'] === $userId || auth_deny();`.

### `auth_deny(): never`

Stops the page with `403 Forbidden`: the output printed so far is discarded and `views/403.php` is sent
inside the default layout (only the fragment for a partial htmx request). Use it for every failed authorization check.
