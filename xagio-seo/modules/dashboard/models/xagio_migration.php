<?php
if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly

if (!class_exists('XAGIO_MODEL_MIGRATION')) {

    class XAGIO_MODEL_MIGRATION
    {

        public static function initialize()
        {
            if (!XAGIO_HAS_ADMIN_PERMISSIONS) return;

            add_action('admin_post_xagio_migrate_rankmath', ['XAGIO_MODEL_MIGRATION', 'migration_RANKMATH']);
            add_action('admin_post_xagio_migrate_yoast', ['XAGIO_MODEL_MIGRATION', 'migration_YOAST']);
            add_action('admin_post_xagio_migrate_aio', ['XAGIO_MODEL_MIGRATION', 'migration_AIO']);

            if (get_transient('XAGIO_MIGRATE_SEO_NOTICE')) {
                add_action('in_admin_header', function () {
                    add_action('admin_notices', ['XAGIO_MODEL_MIGRATION', 'migration_notice']);
                });
            }

            add_action('XAGIO_AUTO_MIGRATION', ['XAGIO_MODEL_MIGRATION', 'autoMigration']);
        }

        public static function migration_notice() {
            echo '<div class="notice notice-success is-dismissible">
                    <p>Xagio has automatically migrated data from other SEO plugins and created a FREE Audit of your website, you can see it in Xagio > Projects, or simply click <a href="/wp-admin/admin.php?page=xagio-projectplanner">here</a></p></div>';

            update_option('XAGIO_MIGRATE_SEO_NOTICE', true);
        }

        public static function autoMigration ()
        {
            // detect rankmath/yoast/aio and migrate if found
            if (is_plugin_active('seo-by-rank-math/rank-math.php')) {
                self::migration_RANKMATH();
            }
            if (is_plugin_active('wordpress-seo/wp-seo.php') || is_plugin_active('wordpress-seo-premium/wp-seo-premium.php')) {
                self::migration_YOAST();
            }
            if (is_plugin_active('all-in-one-seo-pack/all_in_one_seo_pack.php') || is_plugin_active('all-in-one-seo-pack-pro/all_in_one_seo_pack.php')) {
                self::migration_AIO();
            }

            if (!get_option('XAGIO_MIGRATE_SEO')) {
                // Run a Free audit, but only first time
                XAGIO_MODEL_KEYWORDS::auditWebsite('migration');

                set_transient('XAGIO_MIGRATE_SEO_NOTICE', true, 5 * MINUTE_IN_SECONDS);
                update_option('XAGIO_MIGRATE_SEO', true);
            }
        }

        public static function migration_RANKMATH()
        {
            check_ajax_referer('xagio_nonce', '_xagio_nonce');

            global $wpdb;
            $results = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}postmeta WHERE meta_key LIKE '%rank_math_%'", ARRAY_A);
            foreach ($results as $xagio_r) {

                $id = $xagio_r['post_id'];

                // An empty Rank Math value carries nothing: never let it blank a Xagio value
                if (trim((string) $xagio_r['meta_value']) === '') {
                    continue;
                }

                // replace %shortcodes% with {shortcode}
                $xagio_r['meta_value'] = preg_replace('/%([^%]+)%/', '{$1}', $xagio_r['meta_value']);

                update_post_meta($id, 'XAGIO_SEO', 1);

                if ($xagio_r['meta_key'] == 'rank_math_title') {
                    update_post_meta($id, 'XAGIO_SEO_TITLE', $xagio_r['meta_value']);
                }
                if ($xagio_r['meta_key'] == 'rank_math_description') {
                    update_post_meta($id, 'XAGIO_SEO_DESCRIPTION', $xagio_r['meta_value']);
                }
                if ($xagio_r['meta_key'] == 'rank_math_focus_keyword') {
                    update_post_meta($id, 'XAGIO_SEO_TARGET_KEYWORD', $xagio_r['meta_value']);
                }
                if ($xagio_r['meta_key'] == 'rank_math_facebook_title') {
                    update_post_meta($id, 'XAGIO_SEO_FACEBOOK_TITLE', $xagio_r['meta_value']);
                    self::fillIfEmpty($id, 'XAGIO_SEO_TWITTER_TITLE', $xagio_r['meta_value']);
                }
                if ($xagio_r['meta_key'] == 'rank_math_facebook_description') {
                    update_post_meta($id, 'XAGIO_SEO_FACEBOOK_DESCRIPTION', $xagio_r['meta_value']);
                    self::fillIfEmpty($id, 'XAGIO_SEO_TWITTER_DESCRIPTION', $xagio_r['meta_value']);
                }
                if ($xagio_r['meta_key'] == 'rank_math_facebook_image') {
                    update_post_meta($id, 'XAGIO_SEO_FACEBOOK_IMAGE', $xagio_r['meta_value']);
                    self::fillIfEmpty($id, 'XAGIO_SEO_TWITTER_IMAGE', $xagio_r['meta_value']);
                }
            }

            update_option('XAGIO_MIGRATE_RANKMATH', true);
        }

        /**
         * Rank Math shares its Facebook values with Twitter: use them only where Xagio has no Twitter value yet
         */
        private static function fillIfEmpty($post_id, $meta_key, $value)
        {
            if (trim((string) get_post_meta($post_id, $meta_key, true)) === '') {
                update_post_meta($post_id, $meta_key, $value);
            }
        }

        public static function migration_YOAST()
        {
            check_ajax_referer('xagio_nonce', '_xagio_nonce');

            global $wpdb;
            $results = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}postmeta WHERE meta_key LIKE '%_yoast_wpseo_%'", ARRAY_A);

            foreach ($results as $xagio_r) {

                // An empty Yoast value carries nothing: never let it blank a Xagio value
                if (trim((string) $xagio_r['meta_value']) === '') {
                    continue;
                }

                $xagio_r['meta_value'] = self::yoastVars($xagio_r['meta_value']);

                if ($xagio_r['meta_key'] == '_yoast_wpseo_title') {
                    $id = $xagio_r['post_id'];
                    update_post_meta($id, 'XAGIO_SEO_TITLE', $xagio_r['meta_value']);
                    // Enable Meta Robots
                    update_post_meta($id, 'ps_meta_robots_enabled', 1);
                }
                if ($xagio_r['meta_key'] == '_yoast_wpseo_metadesc') {
                    $id = $xagio_r['post_id'];
                    update_post_meta($id, 'XAGIO_SEO_DESCRIPTION', $xagio_r['meta_value']);
                }
                if ($xagio_r['meta_key'] == '_yoast_wpseo_focuskw') {
                    $id = $xagio_r['post_id'];
                    update_post_meta($id, 'XAGIO_SEO_TARGET_KEYWORD', $xagio_r['meta_value']);
                }
                if ($xagio_r['meta_key'] == '_yoast_wpseo_canonical') {
                    $id = $xagio_r['post_id'];
                    update_post_meta($id, 'XAGIO_SEO_CANONICAL_URL', $xagio_r['meta_value']);
                }
                if ($xagio_r['meta_key'] == '_yoast_wpseo_opengraph-title') {
                    $id = $xagio_r['post_id'];
                    update_post_meta($id, 'XAGIO_SEO_FACEBOOK_TITLE', $xagio_r['meta_value']);
                }
                if ($xagio_r['meta_key'] == '_yoast_wpseo_opengraph-description') {
                    $id = $xagio_r['post_id'];
                    update_post_meta($id, 'XAGIO_SEO_FACEBOOK_DESCRIPTION', $xagio_r['meta_value']);
                }
                if ($xagio_r['meta_key'] == '_yoast_wpseo_opengraph-image') {
                    $id = $xagio_r['post_id'];
                    update_post_meta($id, 'XAGIO_SEO_FACEBOOK_IMAGE', $xagio_r['meta_value']);
                }
                if ($xagio_r['meta_key'] == '_yoast_wpseo_twitter-title') {
                    $id = $xagio_r['post_id'];
                    update_post_meta($id, 'XAGIO_SEO_TWITTER_TITLE', $xagio_r['meta_value']);
                }
                if ($xagio_r['meta_key'] == '_yoast_wpseo_twitter-description') {
                    $id = $xagio_r['post_id'];
                    update_post_meta($id, 'XAGIO_SEO_TWITTER_DESCRIPTION', $xagio_r['meta_value']);
                }
                if ($xagio_r['meta_key'] == '_yoast_wpseo_twitter-image') {
                    $id = $xagio_r['post_id'];
                    update_post_meta($id, 'XAGIO_SEO_TWITTER_IMAGE', $xagio_r['meta_value']);
                }
            }

            // Do the settings migration
            $yoast_settings = get_option('wpseo_titles');

            if (!is_array($yoast_settings)) {
                $yoast_settings = [];
            }

            // Container Arrays
            $ps_seo_post_types = get_option('XAGIO_SEO_DEFAULT_POST_TYPES');
            $ps_seo_taxonomies = get_option('XAGIO_SEO_DEFAULT_TAXONOMIES');
            if (!is_array($ps_seo_post_types)) {
                $ps_seo_post_types = [];
            }
            if (!is_array($ps_seo_taxonomies)) {
                $ps_seo_taxonomies = [];
            }

            // Fill in only what Yoast has and Xagio does not: templates the user already set stay as they are
            // (an entry that would stay empty is not created, so Xagio's own defaults can still fill it later)
            foreach (['post', 'page'] as $xagio_type) {
                $xagio_merged = self::mergeYoastTemplate($ps_seo_post_types[$xagio_type] ?? [], $yoast_settings, $xagio_type);
                if (!empty($xagio_merged) || isset($ps_seo_post_types[$xagio_type])) {
                    $ps_seo_post_types[$xagio_type] = $xagio_merged;
                }
            }
            foreach (['category', 'post_tag', 'post_format'] as $xagio_tax) {
                $xagio_merged = self::mergeYoastTemplate($ps_seo_taxonomies[$xagio_tax] ?? [], $yoast_settings, 'tax-' . $xagio_tax);
                if (!empty($xagio_merged) || isset($ps_seo_taxonomies[$xagio_tax])) {
                    $ps_seo_taxonomies[$xagio_tax] = $xagio_merged;
                }
            }

            update_option('XAGIO_SEO_DEFAULT_POST_TYPES', $ps_seo_post_types);
            update_option('XAGIO_SEO_DEFAULT_TAXONOMIES', $ps_seo_taxonomies);
            update_option('XAGIO_MIGRATE_YOAST', true);

        }

        /**
         * Yoast %%var%% to Xagio {var}
         */
        private static function yoastVars($xagio_value)
        {
            // Array mapping fields from the first list to the replacements from the second list
            $fieldMappings = [
                'date'               => 'date',
                'title'              => 'title',
                'parent_title'       => 'parent_title',
                'archive_title'      => '',                // No direct mapping provided
                'sitename'           => 'sitename',
                'sitedesc'           => 'tagline',
                'excerpt'            => 'excerpt',
                'excerpt_only'       => '',                // No direct mapping provided
                'tag'                => 'tag',
                'category'           => 'category',
                'primary_category'   => 'category_primary',
                'category_description' => '',              // No direct mapping provided
                'tag_description'    => '',                // No direct mapping provided
                'term_description'   => '',                // No direct mapping provided
                'term_title'         => 'term_title',
                'searchphrase'       => 'search_query',
                'sep'                => 'sep',
                'pt_single'          => '',                // No direct mapping provided
                'pt_plural'          => '',                // No direct mapping provided
                'modified'           => '',                // No direct mapping provided
                'id'                 => '',                // No direct mapping provided
                'name'               => 'author_name',
                'user_description'   => '',                // No direct mapping provided
                'page'               => 'page',
                'pagetotal'          => '',                // No direct mapping provided
                'pagenumber'         => '',                // No direct mapping provided
                'caption'            => '',                // No direct mapping provided
                'focuskw'            => '',                // No direct mapping provided
                'term404'            => ''                 // No direct mapping provided
            ];

            foreach ($fieldMappings as $from => $to) {
                $xagio_value = str_replace('%%' . $from . '%%', '{' . $to . '}', $xagio_value);
            }

            return $xagio_value;
        }

        /**
         * Yoast's title/description/noindex for one post type or taxonomy ($yoast_key "post", "tax-category"),
         * written into Xagio's template only where Xagio has nothing yet.
         */
        private static function mergeYoastTemplate($xagio_template, $yoast_settings, $yoast_key)
        {
            if (!is_array($xagio_template)) {
                $xagio_template = [];
            }

            $fields = [
                'XAGIO_SEO_TITLE'       => 'title-' . $yoast_key,
                'XAGIO_SEO_DESCRIPTION' => 'metadesc-' . $yoast_key,
            ];
            foreach ($fields as $xagio_field => $yoast_field) {
                $yoast_value = trim(str_replace('%%page%%', '', (string) ($yoast_settings[$yoast_field] ?? '')));
                if ($yoast_value === '' || trim((string) ($xagio_template[$xagio_field] ?? '')) !== '') {
                    continue;
                }
                $xagio_template[$xagio_field] = self::yoastVars($yoast_value);
            }

            // Noindex only if Xagio's switch was never saved; an "off" the user chose stays off
            if (!array_key_exists('XAGIO_SEO_ROBOTS', $xagio_template) && !empty($yoast_settings['noindex-' . $yoast_key])) {
                $xagio_template['XAGIO_SEO_ROBOTS'] = 1;
            }

            return $xagio_template;
        }

        public static function migration_AIO()
        {
            check_ajax_referer('xagio_nonce', '_xagio_nonce');

            global $wpdb;
            $results = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}postmeta WHERE meta_key LIKE '%_aioseo%'", ARRAY_A);
            foreach ($results as $xagio_r) {

                $fieldMappings = [
                    '#author_first_name' => 'author_name',    // Assuming author_name is correct here
                    '#author_last_name'  => 'author_name',    // Assuming author_name is correct here
                    '#author_name'       => 'author_name',
                    '#current_date'      => 'date',
                    '#current_day'       => 'date',
                    '#current_month'     => 'date',
                    '#current_year'      => 'date',
                    '#custom_field'      => '',               // No direct equivalent found
                    '#post_content'      => 'excerpt',
                    '#post_date'         => 'date',
                    '#post_day'          => 'date',
                    '#post_month'        => 'date',
                    '#post_title'        => 'title',
                    '#post_year'         => 'date',
                    '#permalink'         => 'currurl',
                    '#separator_sa'      => 'sep',
                    '#site_title'        => 'sitename',
                    '#tagline'           => 'tagline',
                    '#tax_name'          => 'term_title'
                ];

                foreach ($fieldMappings as $from => $to) {
                    $xagio_r['meta_value'] = str_replace($from, '{' . $to . '}', $xagio_r['meta_value']);
                }

                if ($xagio_r['meta_key'] == '_aioseo_title' || $xagio_r['meta_key'] == '_aioseop_title') {
                    $id = $xagio_r['post_id'];
                    update_post_meta($id, 'XAGIO_SEO_TITLE', $xagio_r['meta_value']);
                }
                if ($xagio_r['meta_key'] == '_aioseo_description' || $xagio_r['meta_key'] == '_aioseop_description') {
                    $id = $xagio_r['post_id'];
                    update_post_meta($id, 'XAGIO_SEO_DESCRIPTION', $xagio_r['meta_value']);
                }
                if ($xagio_r['meta_key'] == '_aioseo_custom_link' || $xagio_r['meta_key'] == '_aioseop_custom_link') {
                    $id = $xagio_r['post_id'];
                    update_post_meta($id, 'XAGIO_SEO_CANONICAL_URL', $xagio_r['meta_value']);
                }
            }
            update_option('XAGIO_MIGRATE_AIO', true);
        }

    }

}