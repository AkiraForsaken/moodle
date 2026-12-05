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
 * Theme settings: colours, home page hero, extra SCSS.
 *
 * @package    theme_mlearn
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/lib.php');

if ($ADMIN->fulltree) {
    $settings = new theme_boost_admin_settingspage_tabs('themesettingmlearn', get_string('configtitle', 'theme_mlearn'));

    // General: colours and extra SCSS.
    $page = new admin_settingpage('theme_mlearn_general', get_string('generalsettings', 'theme_mlearn'));
    $setting = new admin_setting_configcolourpicker('theme_mlearn/brandcolor',
        get_string('brandcolor', 'theme_mlearn'), get_string('brandcolor_desc', 'theme_mlearn'), '#0b5cad');
    $setting->set_updatedcallback('theme_reset_all_caches');
    $page->add($setting);
    $setting = new admin_setting_configcolourpicker('theme_mlearn/navbarcolor',
        get_string('navbarcolor', 'theme_mlearn'), get_string('navbarcolor_desc', 'theme_mlearn'), '#0a3d7a');
    $setting->set_updatedcallback('theme_reset_all_caches');
    $page->add($setting);
    $setting = new admin_setting_scsscode('theme_mlearn/scss',
        get_string('rawscss', 'theme_mlearn'), get_string('rawscss_desc', 'theme_mlearn'), '', PARAM_RAW);
    $setting->set_updatedcallback('theme_reset_all_caches');
    $page->add($setting);
    $settings->add($page);

    // Hero section on the site home page.
    $page = new admin_settingpage('theme_mlearn_hero', get_string('herosettings', 'theme_mlearn'));
    $page->add(new admin_setting_heading('theme_mlearn/heroinfo', '', get_string('herosettings_desc', 'theme_mlearn')));
    $defaults = theme_mlearn_default_hero();
    $page->add(new admin_setting_configtext('theme_mlearn/herotitle',
        get_string('herotitle', 'theme_mlearn'), get_string('herotitle_desc', 'theme_mlearn'),
        $defaults['herotitle'], PARAM_TEXT));
    $page->add(new admin_setting_configtextarea('theme_mlearn/herotext',
        get_string('herotext', 'theme_mlearn'), '', $defaults['herotext'], PARAM_TEXT));
    $page->add(new admin_setting_configtext('theme_mlearn/herobutton',
        get_string('herobutton', 'theme_mlearn'), '', $defaults['herobutton'], PARAM_TEXT));
    $page->add(new admin_setting_configtext('theme_mlearn/herolink',
        get_string('herolink', 'theme_mlearn'), get_string('herolink_desc', 'theme_mlearn'),
        $defaults['herolink'], PARAM_URL));
    $setting = new admin_setting_configstoredfile('theme_mlearn/heroimage',
        get_string('heroimage', 'theme_mlearn'), get_string('heroimage_desc', 'theme_mlearn'),
        'heroimage', 0, ['maxfiles' => 1, 'accepted_types' => ['web_image']]);
    $setting->set_updatedcallback('theme_reset_all_caches');
    $page->add($setting);
    $settings->add($page);

    // Site footer on every page.
    $page = new admin_settingpage('theme_mlearn_footer', get_string('footersettings', 'theme_mlearn'));
    $page->add(new admin_setting_configtextarea('theme_mlearn/footerabout',
        get_string('footerabout', 'theme_mlearn'), get_string('footerabout_desc', 'theme_mlearn'),
        get_string('footerabout_default', 'theme_mlearn'), PARAM_TEXT));
    $page->add(new admin_setting_confightmleditor('theme_mlearn/footercontact',
        get_string('footercontact', 'theme_mlearn'), get_string('footercontact_desc', 'theme_mlearn'),
        get_string('footercontact_default', 'theme_mlearn')));
    $settings->add($page);
}
