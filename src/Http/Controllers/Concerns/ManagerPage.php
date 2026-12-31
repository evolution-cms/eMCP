<?php

declare(strict_types=1);

namespace EvolutionCMS\eMCP\Http\Controllers\Concerns;

use EvolutionCMS\eMCP\Support\ManagerThemeMode;
use Illuminate\Http\Response;

/**
 * Shared bits of the eMCP manager pages. Classes using it define FLASH_KEY.
 */
trait ManagerPage
{
    /**
     * Evo has no abort() helper: refuse with a plain 403 response, like EnsureMcpPermission.
     */
    private function forbidden(): Response
    {
        return new Response((string)__('eMCP::global.errors.forbidden'), 403);
    }

    /**
     * One-shot messages ride on Evo's native session: the manager's Laravel session store is not
     * reliably shared across a redirect, the PHP session always is. A message is kept for the manager
     * who caused it, as a login keeps the session, so another manager signing in
     * in the same browser must not see a token or client secret that was not shown yet.
     * Neither must anyone after ten minutes: the page that shows it opens at once.
     */
    private function flash(string $key, string $value): void
    {
        $_SESSION[static::FLASH_KEY][$key] = ['user' => $this->flashOwner(), 'value' => $value, 'until' => time() + 600];
    }

    private function pullFlash(string $key): string
    {
        $entry = $_SESSION[static::FLASH_KEY][$key] ?? null;
        unset($_SESSION[static::FLASH_KEY][$key]);

        return is_array($entry) && ($entry['user'] ?? null) === $this->flashOwner() && (int)($entry['until'] ?? 0) >= time()
            ? (string)($entry['value'] ?? '')
            : '';
    }

    private function flashOwner(): int
    {
        return (int)evo()->getLoginUserID('mgr');
    }

    /**
     * Manager routes skip ManagerTheme, which is what sets the locale on regular manager pages.
     */
    private function applyManagerLocale(): void
    {
        $lang = (string)evo()->getConfig('manager_language');
        if ($lang !== '' && is_dir(dirname(__DIR__, 4) . '/lang/' . basename($lang))) {
            app()->setLocale($lang);
        }
    }

    private function isDarkTheme(): bool
    {
        $style = ManagerThemeMode::style($_COOKIE, (int)evo()->getConfig('manager_theme_mode'));
        $version = evo()->getVersionData('version');

        return ManagerThemeMode::isDarkPage($style, is_string($version) ? $version : '');
    }

    private function logManagerAction(string $message): void
    {
        try {
            evo()->logEvent(0, 1, $message, 'eMCP');
        } catch (\Throwable) {
            // The event log must never break the page.
        }
    }
}
