<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Theme functions: SCSS assembly and serving of the hero images.
 *
 * @package    theme_mlearn
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Default texts of the hero section.
 *
 * @return array setting name => text
 */
function theme_mlearn_default_hero(): array {
    return [
        'herotitle' => 'Personalized Microlearning Recommendations using Moodle Learning Analytics',
        'herotext' => 'Short lessons, practice and checks, chosen for what you already know in each skill.',
        'herobutton' => 'My courses',
        'herolink' => '/my/courses.php',
    ];
}

/**
 * Main SCSS: the Boost default preset followed by this theme's rules.
 *
 * @param theme_config $theme
 * @return string
 */
function theme_mlearn_get_main_scss_content($theme) {
    global $CFG;
    $scss = file_get_contents($CFG->dirroot . '/theme/boost/scss/preset/default.scss');
    $scss .= "\n" . file_get_contents(__DIR__ . '/scss/post.scss');
    return $scss;
}

/**
 * SCSS variables placed before the preset (brand colour, navbar colour).
 *
 * @param theme_config $theme
 * @return string
 */
function theme_mlearn_get_pre_scss($theme) {
    $scss = file_get_contents(__DIR__ . '/scss/pre.scss');
    if (!empty($theme->settings->brandcolor)) {
        $scss .= '$primary: ' . $theme->settings->brandcolor . ";\n";
    }
    if (!empty($theme->settings->navbarcolor)) {
        $scss .= '$mlearn-navbar-bg: ' . $theme->settings->navbarcolor . ";\n";
    }
    return $scss;
}

/**
 * Extra SCSS entered by the administrator.
 *
 * @param theme_config $theme
 * @return string
 */
function theme_mlearn_get_extra_scss($theme) {
    return !empty($theme->settings->scss) ? $theme->settings->scss : '';
}

/**
 * Context of the hero section on the site home page; null when it has no title.
 *
 * @param theme_config $theme
 * @return array|null
 */
function theme_mlearn_hero(theme_config $theme): ?array {
    $title = trim($theme->settings->herotitle ?? '');
    if ($title === '') {
        return null;
    }
    $link = trim($theme->settings->herolink ?? '');
    $image = $theme->setting_file_url('heroimage', 'heroimage');
    return [
        'title' => format_string($title),
        'text' => format_string($theme->settings->herotext ?? ''),
        'link' => $link !== '' ? (new moodle_url($link))->out(false) : '',
        'buttontext' => format_string($theme->settings->herobutton ?? '') ?: get_string('view'),
        'image' => $image ? (string) $image : '',
    ];
}

/**
 * Serves the files uploaded in the theme settings.
 *
 * @param stdClass $course
 * @param stdClass $cm
 * @param context $context
 * @param string $filearea
 * @param array $args
 * @param bool $forcedownload
 * @param array $options
 * @return bool
 */
function theme_mlearn_pluginfile($course, $cm, $context, $filearea, $args, $forcedownload, array $options = []) {
    if ($context->contextlevel == CONTEXT_SYSTEM && $filearea === 'heroimage') {
        $theme = theme_config::load('mlearn');
        if (!array_key_exists('cacheability', $options)) {
            $options['cacheability'] = 'public';
        }
        return $theme->setting_file_serve($filearea, $args, $forcedownload, $options);
    }
    send_file_not_found();
}
