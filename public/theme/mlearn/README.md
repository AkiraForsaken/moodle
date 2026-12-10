# theme_mlearn: MicroLearning LMS

A Boost child theme. Every page keeps Boost's layout and features; the theme
changes the look:

- a coloured top navigation bar with the logo in the top-left corner on every page;
- a site home page with a full-width hero (title, text, button, the three steps of a
  skill) and three "how it works" cards above the announcements and course list;
- Home and Dashboard up to 1200 px wide, My courses up to 1100 px;
- My courses grouped by course category (collapsible headings), on every page of the paged list;
- a site footer on every page (about, contact, links), texts in the theme settings;
- section headings, course lists, dashboard course cards and blocks in the brand colour;
- the recommendation block (`block_microlearning`) marked with a green accent.

| File | Purpose |
| --- | --- |
| `pix/logo.png` | **the logo** (see below) |
| `scss/pre.scss` | default colours (`$primary`, `$mlearn-navbar-bg`) |
| `scss/post.scss` | all style rules |
| `templates/hero.mustache`, `templates/features.mustache` | the hero, the three cards |
| `cli/setup_demo_site.php` | Home / Dashboard / My courses navigation (below) |
| `layout/frontpage.php`, `templates/frontpage.mustache` | site home = Boost drawers layout + hero |
| `templates/sitefooter.mustache`, `templates/theme_boost/footer.mustache` | the site footer (the second overrides Boost's footer to include it) |
| `templates/block_myoverview/*.mustache` | My courses: sorted by category, collapsible category headings |
| `classes/output/core_renderer.php` | logo in the navbar; footer context (`mlearn_footer()`) |
| `settings.php` | brand colour, navbar colour, hero, extra SCSS |

## The logo

The theme ships `pix/logo.png`. Replace it with your own file, keeping the base name `logo`:

- a PNG: overwrite `pix/logo.png`;
- an SVG: save it as `pix/logo.svg` **and delete `pix/logo.png`** (Moodle prefers the SVG when both exist, so the PNG would just be unused).

The bar is dark blue and the logo is shown at most 40 px high, so a white or
transparent-background version of the logo reads best. Purge the caches
afterwards. A compact logo uploaded under *Site administration > Appearance >
Logos* takes precedence over the file.

## Install and select

```bash
docker exec moodle-docker-webserver-1 php /var/www/html/admin/cli/upgrade.php --non-interactive
docker exec moodle-docker-webserver-1 php /var/www/html/admin/cli/cfg.php --name=theme --set=mlearn
docker exec moodle-docker-webserver-1 php /var/www/html/admin/cli/purge_caches.php
docker exec moodle-docker-cron-1 php /var/www/html/admin/cli/purge_caches.php
```

Back to Boost: the same `cfg.php` command with `--set=boost`.

## Site setup for the demo

Tabs Home / Dashboard / My courses; the logo and the login lead to Home; the
Dashboard holds Timeline and Calendar (Course overview stays on My courses);
every personal dashboard is reset to that default. A dry run lists the changes:

```bash
S=/var/www/html/public/theme/mlearn/cli/setup_demo_site.php
docker exec moodle-docker-webserver-1 php $S --announcement --hero-texts            # dry run
docker exec moodle-docker-webserver-1 php $S --apply --announcement --hero-texts    # after a DB backup
docker exec moodle-docker-cron-1 php /var/www/html/admin/cli/purge_caches.php
```

`--announcement` posts one welcome message in Site announcements (only if it
is empty); `--hero-texts` resets the hero texts to the defaults in
`theme_mlearn_default_hero()`. Dashboards are reset only when the default
dashboard changes.

## Settings

*Site administration > Appearance > Themes > MicroLearning LMS*: brand and
navbar colours; *Home page hero*: title, text, button text, link and an optional
background image (about 1600 × 500 px). An empty title hides the hero; without
an image it shows a gradient in the navbar colour.

## Where each text lives

| Text | Change it in | Shows after |
| --- | --- | --- |
| hero title, text, button, link, image | theme settings > *Home page hero* | saving |
| footer about and contact | theme settings > *Footer* | saving |
| feature cards, three steps, headings | `lang/en/theme_mlearn.php` | a cache purge |
| layout and markup | `templates/*.mustache` | a cache purge |
| colours and spacing | `scss/*.scss` | a cache purge |

`theme_mlearn_default_hero()` in `lib.php` only gives the first value of the
hero settings; once saved, the setting wins (`setup_demo_site.php --apply
--hero-texts` copies the defaults over). While editing, the site can skip the
string and template caches:

```bash
docker exec moodle-docker-webserver-1 php /var/www/html/admin/cli/cfg.php --name=langstringcache --set=0
docker exec moodle-docker-webserver-1 php /var/www/html/admin/cli/cfg.php --name=cachetemplates --set=0
# back to normal: the same with --set=1
```

SCSS is compiled once and cached; after a change to `scss/` purge the caches.
