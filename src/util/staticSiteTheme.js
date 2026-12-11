/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Keep in sync with StaticSite::ALLOWED_THEMES and the theme literal in ResponseDefinitions.php
export const THEME_GREYSCALE = 'greyscale'
export const THEME_BLUE = 'blue'
export const THEME_RED = 'red'
export const THEME_ORANGE = 'orange'
export const THEME_PINK = 'pink'
export const THEME_GREEN = 'green'
export const THEME_RAINBOW = 'rainbow'
export const THEME_HIGH_CONTRAST = 'high-contrast'
export const THEMES = [
	THEME_GREYSCALE,
	THEME_BLUE,
	THEME_RED,
	THEME_ORANGE,
	THEME_PINK,
	THEME_GREEN,
	THEME_RAINBOW,
	THEME_HIGH_CONTRAST,
]

/**
 * Colors to preview a theme with, in the order they appear from top left to bottom right
 *
 * Approximation of the colors the publish service uses for links, the active page and the menu bar.
 */
export const THEME_COLORS = {
	[THEME_GREYSCALE]: ['#8c8c8c', '#3b3b3b'],
	[THEME_BLUE]: ['#0082c9', '#00456b'],
	[THEME_RED]: ['#d33a33', '#7a1b17'],
	[THEME_ORANGE]: ['#e8820c', '#8a4400'],
	[THEME_PINK]: ['#e35f9e', '#8a2a5c'],
	[THEME_GREEN]: ['#46ba61', '#1c6b35'],
	[THEME_RAINBOW]: ['#d33a33', '#f0932b', '#46ba61', '#0082c9', '#9b59b6'],
	[THEME_HIGH_CONTRAST]: ['#ffffff', '#000000'],
}

/**
 * CSS background for the preview of a theme: its colors in diagonal stripes of equal width
 *
 * @param {string} theme Theme to preview
 * @return {string} CSS background value
 */
export function themePreviewBackground(theme) {
	const colors = THEME_COLORS[theme] ?? THEME_COLORS[THEME_GREYSCALE]
	const stripeWidth = 100 / colors.length
	const stripes = colors.map((color, index) => `${color} ${index * stripeWidth}% ${(index + 1) * stripeWidth}%`)
	return `linear-gradient(135deg, ${stripes.join(', ')})`
}
