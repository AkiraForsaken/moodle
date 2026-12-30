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
 * Sets up the site navigation for the demonstration: Home / Dashboard / My courses.
 *
 * - Home tab on, logo and login land on the site home (with the hero);
 * - My courses tab on (its page keeps the Course overview block);
 * - default Dashboard = Timeline + Calendar, no Course overview; every user's
 *   dashboard is reset to this default;
 * - optional: one welcome post in Site announcements;
 * - optional: the default hero texts.
 *
 * Dry run unless --apply is given. Back up the database first.
 *
 * @package    theme_mlearn
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->dirroot . '/my/lib.php');

[$options, $unrecognised] = cli_get_params(
    ['apply' => false, 'announcement' => false, 'hero-texts' => false, 'help' => false],
    ['h' => 'help']
);
if ($unrecognised) {
    cli_error('Unknown option: ' . implode(', ', $unrecognised));
}
if ($options['help']) {
    echo "Usage: php setup_demo_site.php [--apply] [--announcement] [--hero-texts]\n" .
        "  --apply         make the changes (default: only show them)\n" .
        "  --announcement  also post a welcome message in Site announcements (once)\n" .
        "  --hero-texts    reset the home page hero texts to the defaults\n";
    exit(0);
}
$apply = !empty($options['apply']);
$prefix = $apply ? '' : '[dry run] ';

// 1. Navigation and home page.
// Front page items: 0 = announcements, 5 = enrolled courses, 6 = all courses.
$config = [
    'enablemyhome' => 1,
    'enablemycourses' => 1,
    'enabledashboard' => 1,
    'defaulthomepage' => HOMEPAGE_SITE,
    'frontpage' => '0,6',
    'frontpageloggedin' => '0,5',
];
foreach ($config as $name => $value) {
    $current = get_config('core', $name);
    if ((string) $current === (string) $value) {
        mtrace("ok      $name = $value");
        continue;
    }
    mtrace("{$prefix}set     $name: " . var_export($current, true) . " -> $value");
    if ($apply) {
        set_config($name, $value);
    }
}

// 2. Default dashboard: Timeline then Calendar in the main area, no Course overview.
$page = $DB->get_record('my_pages', ['userid' => null, 'name' => MY_PAGE_DEFAULT, 'private' => MY_PAGE_PRIVATE], '*', MUST_EXIST);
$syscontext = context_system::instance();
$blocks = $DB->get_records('block_instances', [
    'parentcontextid' => $syscontext->id,
    'pagetypepattern' => 'my-index',
    'subpagepattern' => (string) $page->id,
]);
$wanted = [
    'timeline' => ['content', 0],
    'calendar_month' => ['content', 1],
    'recentlyaccesseditems' => ['side-pre', 0],
];
$present = [];
$dashboardchanged = false;
foreach ($blocks as $block) {
    $present[$block->blockname] = true;
    if ($block->blockname === 'myoverview') {
        $dashboardchanged = true;
        mtrace("{$prefix}remove  block myoverview (id {$block->id}) from the default dashboard");
        if ($apply) {
            blocks_delete_instance($block);
        }
        continue;
    }
    if (!isset($wanted[$block->blockname])) {
        mtrace("keep    block {$block->blockname} ({$block->defaultregion})");
        continue;
    }
    [$region, $weight] = $wanted[$block->blockname];
    if ($block->defaultregion === $region && (int) $block->defaultweight === $weight) {
        mtrace("ok      block {$block->blockname} in $region");
        continue;
    }
    $dashboardchanged = true;
    mtrace("{$prefix}move    block {$block->blockname}: {$block->defaultregion} -> $region (weight $weight)");
    if ($apply) {
        $DB->update_record('block_instances', (object) [
            'id' => $block->id, 'defaultregion' => $region, 'defaultweight' => $weight, 'timemodified' => time(),
        ]);
        $DB->delete_records('block_positions', ['blockinstanceid' => $block->id]);
    }
}
foreach ($wanted as $name => [$region, $weight]) {
    if (empty($present[$name]) && $name !== 'recentlyaccesseditems') {
        $dashboardchanged = true;
        mtrace("{$prefix}add     block $name in $region");
        if ($apply) {
            $blockid = $DB->insert_record('block_instances', (object) [
                'blockname' => $name, 'parentcontextid' => $syscontext->id, 'showinsubcontexts' => 0,
                'requiredbytheme' => 0, 'pagetypepattern' => 'my-index', 'subpagepattern' => (string) $page->id,
                'defaultregion' => $region, 'defaultweight' => $weight, 'configdata' => '',
                'timecreated' => time(), 'timemodified' => time(),
            ]);
            \context_block::instance($blockid); // Every block instance needs its context.
        }
    }
}

// 3. When the default changed, every user's own dashboard copy goes back to it.
$copies = $DB->count_records_select('my_pages', 'userid IS NOT NULL AND private = ? AND name = ?',
    [MY_PAGE_PRIVATE, MY_PAGE_DEFAULT]);
if (!$dashboardchanged) {
    $copies = 0;
}
mtrace("{$prefix}reset   $copies personal dashboard(s) to the default");
if ($apply && $copies) {
    my_reset_page_for_all_users(MY_PAGE_PRIVATE, 'my-index');
}

// 4. Optional welcome post in Site announcements.
if (!empty($options['announcement'])) {
    require_once($CFG->dirroot . '/mod/forum/lib.php');
    $forum = $apply ? forum_get_course_forum(SITEID, 'news') : $DB->get_record('forum', ['course' => SITEID, 'type' => 'news']);
    $exists = $forum && $DB->record_exists('forum_discussions', ['forum' => $forum->id]);
    if ($exists) {
        mtrace('ok      Site announcements already has a post');
    } else {
        mtrace("{$prefix}post    a welcome message in Site announcements");
        if ($apply) {
            get_string_manager()->reset_caches(); // Strings added since the last cache purge.
            $admin = get_admin();
            \core\session\manager::set_user($admin);
            $cm = get_coursemodule_from_instance('forum', $forum->id, SITEID, false, MUST_EXIST);
            $discussion = (object) [
                'course' => SITEID,
                'forum' => $forum->id,
                'name' => get_string('demoannouncementtitle', 'theme_mlearn'),
                'message' => get_string('demoannouncementmessage', 'theme_mlearn'),
                'messageformat' => FORMAT_HTML,
                'messagetrust' => 0,
                'mailnow' => 0,
                'groupid' => -1,
                'attachments' => null,
                'itemid' => 0,
                'timestart' => 0,
                'timeend' => 0,
                'pinned' => FORUM_DISCUSSION_UNPINNED,
                'cmidnumber' => $cm->idnumber,
            ];
            forum_add_discussion($discussion);
        }
    }
}

// 5. Optional: default hero texts (an uploaded image is left as it is).
if (!empty($options['hero-texts'])) {
    require_once($CFG->dirroot . '/theme/mlearn/lib.php');
    foreach (theme_mlearn_default_hero() as $name => $text) {
        if ((string) get_config('theme_mlearn', $name) === $text) {
            continue;
        }
        mtrace("{$prefix}set     theme_mlearn/$name = $text");
        if ($apply) {
            set_config($name, $text, 'theme_mlearn');
        }
    }
    // Slide settings (slideN*) are not used by this theme; remove them.
    foreach (array_keys((array) get_config('theme_mlearn')) as $name) {
        if (preg_match('/^slide\d/', $name)) {
            mtrace("{$prefix}unset   theme_mlearn/$name");
            if ($apply) {
                unset_config($name, 'theme_mlearn');
            }
        }
    }
}

if ($apply) {
    purge_all_caches();
    mtrace('Done. Caches purged here; also run admin/cli/purge_caches.php in the cron container.');
} else {
    mtrace('Nothing changed. Run again with --apply.');
}
