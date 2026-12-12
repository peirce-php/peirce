<?php

declare(strict_types=1);

/*
 * Flash messages: stored in the session by a page (usually right before http_redirect()) and shown once
 * by the next page with the layout, which takes them out of the session.
 */

/** Message types: each one is also the data-variant of the message in the layout. */
const FLASH_TYPES = ['info', 'success', 'danger'];

/** Session key of the pending messages. */
const FLASH_SESSION_KEY = '_flash';

/**
 * Adds a message for the next page shown with the layout.
 *
 * @param array{token: ?string, data: array<string, mixed>, created_at: ?int, had_cookie: bool, new_token: bool, stale: list<string>} $session
 * @param-out array{token: ?string, data: array<string, mixed>, created_at: ?int, had_cookie: bool, new_token: bool, stale: list<string>} $session
 */
function flash_set(array &$session, string $type, string $message): void
{
    if (!in_array($type, FLASH_TYPES, true)) {
        throw new InvalidArgumentException("Unknown flash type: $type");
    }
    sess_set($session, FLASH_SESSION_KEY, [...flash_peek($session), ['type' => $type, 'message' => $message]]);
}

/**
 * The pending messages, without removing them.
 *
 * @return list<array{type: string, message: string}>
 */
function flash_peek(array $session): array
{
    $messages = sess_get($session, FLASH_SESSION_KEY, []);
    return is_array($messages) ? $messages : [];
}

/**
 * The pending messages, removed from the session: each one is shown once.
 *
 * @param array{token: ?string, data: array<string, mixed>, created_at: ?int, had_cookie: bool, new_token: bool, stale: list<string>} $session
 * @param-out array{token: ?string, data: array<string, mixed>, created_at: ?int, had_cookie: bool, new_token: bool, stale: list<string>} $session
 * @return list<array{type: string, message: string}>
 */
function flash_take(array &$session): array
{
    $messages = flash_peek($session);
    if ($messages !== []) {
        sess_forget($session, FLASH_SESSION_KEY);
    }
    return $messages;
}

/**
 * HTML of the pending messages, removed from the session: the layout prints it at the top of <main>.
 * role="status" lets screen readers announce them.
 *
 * @param array{token: ?string, data: array<string, mixed>, created_at: ?int, had_cookie: bool, new_token: bool, stale: list<string>} $session
 * @param-out array{token: ?string, data: array<string, mixed>, created_at: ?int, had_cookie: bool, new_token: bool, stale: list<string>} $session
 */
function flash_render(array &$session): string
{
    return flash_take($session)
        |> (static fn(array $messages): array => array_map(
            static fn(array $m): string => '<p role="status" data-variant="' . e($m['type']) . '">' . e($m['message']) . '</p>',
            $messages,
        ))
        |> (static fn(array $html): string => implode("\n", $html));
}
