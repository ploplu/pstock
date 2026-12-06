<?php
declare(strict_types=1);

/*
 * Colour themes: plain CSS edited by admins (Admin → Themes), loaded after assets/style.css.
 * Themes usually only redefine the colour variables of :root; each user picks one in My account,
 * otherwise the site default is used.
 */

const THEME_DARK_CSS = <<<CSS
:root {
    color-scheme: dark;
    --bg: #14161b;
    --surface: #1d2027;
    --text: #e6e8ec;
    --muted: #9aa1ad;
    --border: #2d313a;
    --primary: #3b82f6;
    --primary-text: #ffffff;
    --danger: #dc2626;
    --success-bg: #12301f; --success-fg: #86efac;
    --error-bg: #3a1618;   --error-fg: #fca5a5;
    --warn-bg: #3a2e10;    --warn-fg: #fde68a;
    --tag-bg: #262b45;     --tag-fg: #c7d2fe;
    --room: #22d3ee; --shelf: #a78bfa; --box: #fbbf24;
    --building: #cbd5e1; --floor: #5eead4;
    --shadow: none;
}
CSS;

const THEME_LIGHT_CSS = <<<CSS
:root {
    color-scheme: light;
    --bg: #f5f6f8;
    --surface: #ffffff;
    --text: #1f2430;
    --muted: #6b7280;
    --border: #e3e5ea;
    --primary: #2563eb;
    --primary-text: #ffffff;
    --danger: #dc2626;
    --success-bg: #e7f6ec; --success-fg: #166534;
    --error-bg: #fdecec;   --error-fg: #991b1b;
    --warn-bg: #fff7e0;    --warn-fg: #854d0e;
    --tag-bg: #eef2ff;     --tag-fg: #3730a3;
    --room: #0e7490; --shelf: #7c3aed; --box: #b45309;
    --building: #475569; --floor: #0f766e;
    --shadow: 0 1px 2px rgba(0, 0, 0, .05), 0 1px 8px rgba(0, 0, 0, .04);
}
CSS;

function themes_all(): array
{
    return q('SELECT * FROM themes ORDER BY sort_order, name COLLATE NOCASE')->fetchAll();
}

/** Id of the site default theme (Admin → Themes), or null when it no longer exists. */
function default_theme_id(): ?int
{
    $id = (int)setting_get('default_theme', '0');
    return $id && q('SELECT 1 FROM themes WHERE id = ?', [$id])->fetchColumn() ? $id : null;
}

/** Theme of the current page: the user's choice, else the site default, else the first theme. */
function current_theme(): ?array
{
    static $theme = false;
    if ($theme === false) {
        $id = (int)(current_user()['theme_id'] ?? 0) ?: default_theme_id();
        $theme = ($id ? q('SELECT * FROM themes WHERE id = ?', [$id])->fetch() : null)
            ?: (q('SELECT * FROM themes ORDER BY sort_order, name COLLATE NOCASE LIMIT 1')->fetch() ?: null);
    }
    return $theme;
}

/** <style> element with the current theme ("</" is escaped so the CSS cannot close the element). */
function theme_style_tag(): string
{
    $theme = current_theme();
    if (!$theme || trim($theme['css']) === '') {
        return '';
    }
    return '<style id="theme" data-theme="' . h($theme['name']) . '">' . str_replace('</', '<\/', $theme['css']) . '</style>';
}
