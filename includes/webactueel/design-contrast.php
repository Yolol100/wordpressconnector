<?php
// SPDX-FileCopyrightText: 2026 GoBuildWP <dev@gobuildwp.com>
// SPDX-License-Identifier: GPL-2.0-or-later
// Adapted from includes/design/contrast.php at 1cd77f670ee88a2176c97097537d646bd9a214ee; strict standalone hex parsing.
declare(strict_types=1);
namespace Webactueel\Cowboy\Contrast;
defined('ABSPATH') || exit;

/** WCAG AA for normal text. */
const AA_NORMAL = 4.5;

/** WCAG AA for large text (18.66px bold, or 24px), and for UI components. */
const AA_LARGE = 3.0;

/** WCAG AAA for normal text. */
const AAA_NORMAL = 7.0;

/**
 * Relative luminance of a hex colour, per WCAG 2.x.
 *
 * Returns null for anything that is not a six-digit hex, so callers can skip a
 * token rather than treat an unparsable value as black.
 */
function luminance(string $hex): ?float
{
    $value = normalize_hex($hex);
    if (preg_match('/^[0-9a-f]{6}$/i', $value) !== 1) {
        return null;
    }
    $channels = [];
    foreach ([0, 2, 4] as $offset) {
        $channel = ((int) hexdec(substr($value, offset: $offset, length: 2))) / 255;
        $channels[] = $channel <= 0.04045 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
    }

    return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
}

/** Contrast ratio between two hex colours, or null if either is unreadable. */
function ratio(string $foreground, string $background): ?float
{
    $first = luminance($foreground);
    $second = luminance($background);
    if ($first === null || $second === null) {
        return null;
    }
    $lighter = max($first, $second);
    $darker = min($first, $second);

    return ($lighter + 0.05) / ($darker + 0.05);
}

/** The strictest WCAG level a ratio satisfies for normal-size text. */
function grade(float $ratio): string
{
    if ($ratio >= AAA_NORMAL) {
        return 'AAA';
    }
    if ($ratio >= AA_NORMAL) {
        return 'AA';
    }
    if ($ratio >= AA_LARGE) {
        return 'AA-large';
    }

    return 'fail';
}



function normalize_hex(string $value): string {
    if (!preg_match('/^#[0-9a-f]{3}(?:[0-9a-f]{3})?$/iD', $value)) return '';
    $value = substr($value, 1);
    if (strlen($value) === 3) {
        $value = $value[0].$value[0].$value[1].$value[1].$value[2].$value[2];
    }
    return strtolower($value);
}
