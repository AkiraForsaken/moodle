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

namespace theme_mlearn\output;

/**
 * Core renderer: puts the theme logo in the top-left corner of every page.
 *
 * @package    theme_mlearn
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class core_renderer extends \theme_boost\output\core_renderer {

    /**
     * The compact logo set in Site administration > Appearance > Logos wins;
     * otherwise the file pix/logo.svg (or pix/logo.png) of this theme is used.
     *
     * @param int $maxwidth
     * @param int $maxheight
     * @return \moodle_url|false
     */
    public function get_compact_logo_url($maxwidth = 300, $maxheight = 300) {
        $adminlogo = parent::get_compact_logo_url($maxwidth, $maxheight);
        return $adminlogo ?: $this->image_url('logo', 'theme_mlearn');
    }

    /**
     * Always show the logo in the navbar.
     *
     * @return bool
     */
    public function should_display_navbar_logo() {
        return true;
    }

    /**
     * Context of the site footer (theme_mlearn/sitefooter); false on pages without a footer.
     *
     * @return array|false
     */
    public function mlearn_footer() {
        global $CFG, $SITE;
        if (during_initial_install() || in_array($this->page->pagelayout, ['popup', 'embedded', 'print', 'redirect',
                'maintenance', 'frametop', 'secure'])) {
            return false;
        }
        $settings = $this->page->theme->settings;
        $links = [['url' => (new \moodle_url('/'))->out(false), 'text' => get_string('home')]];
        if (isloggedin() && !isguestuser()) {
            if (!empty($CFG->enabledashboard)) {
                $links[] = ['url' => (new \moodle_url('/my/'))->out(false), 'text' => get_string('myhome')];
            }
            if (!empty($CFG->enablemycourses)) {
                $links[] = ['url' => (new \moodle_url('/my/courses.php'))->out(false), 'text' => get_string('mycourses')];
            }
        }
        $links[] = ['url' => (new \moodle_url('/course/index.php'))->out(false), 'text' => get_string('courses')];
        $context = \context_system::instance();
        $contact = $settings->footercontact ?? '';
        return [
            'sitename' => format_string($SITE->fullname, true, ['context' => $context]),
            'logourl' => (string) $this->get_compact_logo_url(),
            'about' => format_string($settings->footerabout ?? '', true, ['context' => $context]),
            'contact' => $contact !== '' ? format_text($contact, FORMAT_HTML, ['context' => $context]) : '',
            'links' => $links,
            'year' => date('Y'),
        ];
    }
}
