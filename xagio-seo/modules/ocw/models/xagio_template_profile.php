<?php
if (!defined('ABSPATH'))
    exit; // Exit if accessed directly

/**
 * Puts the business profile (XAGIO_SEO_PROFILES) into the parts of an Elementor template that Agent X
 * doesn't send to the AI: header, footer, Contact, Legal, maps, call and email links, social links, logo.
 *
 * Runs once, when an Agent X build finishes. The template kit the build was made from is the reference:
 * a field is only changed while it still says what the same field of the same element says in the kit, or, on
 * the pages of the build, what the AI has written into it. Whatever the owner has edited or added stays, and
 * so does everything that wasn't imported for this build. A profile field that is empty leaves the template's
 * text as it is. No AI requests.
 */
if (!class_exists('XAGIO_MODEL_TEMPLATE_PROFILE')) {

    class XAGIO_MODEL_TEMPLATE_PROFILE
    {
        // Settings of Elementor widgets that hold visible text
        private static $text_keys = [
            'title', 'title_text', 'text', 'editor', 'description', 'description_text', 'tab_title', 'tab_content',
            'item_title', 'item_description', 'testimonial_content', 'heading', 'sub_heading', 'content', 'html',
            'caption', 'button', 'button_text', 'alert_title', 'alert_description', 'inner_text', 'before_text',
            'after_text', 'highlighted_text', 'title_text_a', 'title_text_b', 'description_text_a', 'description_text_b',
        ];

        private static $social_icons = [
            'facebook'  => 'facebook',
            'youtube'   => 'youtube',
            'instagram' => 'instagram',
            'linkedin'  => 'linkedin',
            'twitter'   => 'x',
            'x-twitter' => 'x',
            'tiktok'    => 'tiktok',
            'pinterest' => 'pinterest',
        ];

        const PHONE  = '/(?:(?<![\w.,#\/\-+])|(?<=[a-z])(?=\+))(?:\+\s?)?\(?\+?\d[\d\s().\-–]{5,}\d(?![\w%])/u';
        const EMAIL  = '/[\w.+\-]+@[\w\-]+(?:(?:\.+|&amp;)[\w\-]+)*/u';
        const STREET = '/\b(?:st|street|ave|avenue|road|rd|blvd|boulevard|drive|lane|lan|cir|turnpike|floor|suite)\b/iu';
        const PLACE  = '/\b(?:california|new yor?k?|usa|u\.s|london|united kingdom|tokyo|zurich|jakarta|city)\b/iu';
        const NAME   = '/(?i:\[\s*(?:insert\s+)?(?:your\s+)?[\w ]{0,30}name(?:\s+here)?\s*\])|\b(?:Your\s+)?(?:Business|Company|Comany)\s+Name\b/u';

        // The texts the AI has written into a page, until the build is finished
        const WRITTEN = '_xagio_ocw_written';

        public static function initialize()
        {
        }

        // ------------------------------------------------------------------ build

        /** Called when the AI's texts are put into a page: $before and $after are its _elementor_data. */
        public static function rememberWritten($post_id, $before, $after)
        {
            update_post_meta($post_id, self::WRITTEN, array_keys(self::findWritten($before, $after)));
        }

        /** Only what the AI has changed. A text it gave back as it was can be the template's or the owner's. */
        public static function findWritten($before, $after, $element = '')
        {
            $written = [];
            if (!is_array($after)) {
                return $written;
            }
            if (isset($after['elType'], $after['id'])) {
                $element = (string) $after['id'];
            }
            foreach ($after as $key => $value) {
                $old = is_array($before) && isset($before[$key]) ? $before[$key] : null;
                if (is_array($value)) {
                    $written += self::findWritten($old, $value, $element);
                } else if (is_string($value) && in_array($key, self::$text_keys, true) && is_string($old) && trim($old) !== trim($value)) {
                    $written[self::writtenKey($element, $value)] = true;
                }
            }

            return $written;
        }

        private static function writtenKey($element, $text)
        {
            return md5($element . '|' . trim($text));
        }

        /**
         * @param int[]  $ai_posts pages this build has written with the AI
         * @param array  $kit      the template kit, see readKit()
         * @return int   number of changed pages and templates
         */
        public static function applyToSite($ai_posts, $kit)
        {
            $profile = self::getProfile();
            $changed = 0;
            $logo    = self::getSiteLogo($kit);
            $colors  = self::getSiteColors();

            foreach (self::getDocuments($ai_posts) as $post_id) {
                $raw  = get_post_meta($post_id, '_elementor_data', true);
                $data = is_array($raw) ? $raw : json_decode((string) $raw, true);
                if (!is_array($data)) {
                    continue;
                }

                $written = get_post_meta($post_id, self::WRITTEN, true);
                $new     = self::applyToData($data, $profile, $kit, [
                    'written' => is_array($written) ? array_fill_keys($written, true) : [],
                    'type'    => (string) get_post_meta($post_id, '_elementor_template_type', true),
                    'logo'    => $logo,
                    'colors'  => $colors,
                ]);

                if ($new === $data) {
                    continue;
                }

                $json = wp_json_encode($new);
                if ($json === false) {
                    continue;
                }

                update_post_meta($post_id, '_elementor_data', wp_slash($json));
                $changed++;
            }

            return $changed;
        }

        /** The pages of this build, and the templates and pages that Elementor imported together with them. */
        private static function getDocuments($ai_posts)
        {
            $ids      = array_filter(array_map('intval', (array) $ai_posts));
            $sessions = [];
            foreach ($ids as $id) {
                $session = get_post_meta($id, '_elementor_import_session_id', true);
                if (is_string($session) && $session !== '') {
                    $sessions[$session] = $session;
                }
            }

            if ($sessions) {
                $ids = array_merge($ids, get_posts([
                    'post_type'   => ['elementor_library', 'page'],
                    'post_status' => 'publish',
                    'numberposts' => -1,
                    'fields'      => 'ids',
                    // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
                    'meta_query'  => [
                        [
                            'key'     => '_elementor_import_session_id',
                            'value'   => array_values($sessions),
                            'compare' => 'IN',
                        ],
                    ],
                ]));
            }

            return array_values(array_unique(array_map('intval', $ids)));
        }

        // ------------------------------------------------------------------ profile

        public static function getProfile()
        {
            $all     = get_option('XAGIO_SEO_PROFILES', []);
            $all     = is_array($all) ? $all : [];
            $contact = isset($all['contact_details']) && is_array($all['contact_details']) ? $all['contact_details'] : [];
            $social  = isset($all['social_media']) && is_array($all['social_media']) ? $all['social_media'] : [];

            $get = function ($key) use ($contact) {
                return isset($contact[$key]) && is_scalar($contact[$key]) ? trim(wp_strip_all_tags((string) $contact[$key])) : '';
            };

            $links = [];
            foreach ($social as $key => $url) {
                $url = is_scalar($url) ? trim((string) $url) : '';
                if ($url === '') {
                    continue;
                }
                if (!preg_match('~^https?://~i', $url)) {
                    $url = 'https://' . ltrim($url, '/');
                }
                $url = esc_url_raw($url);
                if ($url) {
                    $links[$key] = $url;
                }
            }

            return [
                'name'      => $get('business_name'),
                'phone'     => $get('business_phone'),
                'phone_alt' => $get('business_alternate_phone'),
                'email'     => $get('business_email'),
                'address'   => self::joinAddress($contact, false),
                'map'       => self::getMapAddress(),
                'social'    => $links,
            ];
        }

        /** What a map shows: the full address from the profile, without a street the location of the build. */
        public static function getMapAddress()
        {
            $all     = get_option('XAGIO_SEO_PROFILES', []);
            $contact = is_array($all) && isset($all['contact_details']) && is_array($all['contact_details']) ? $all['contact_details'] : [];

            if (isset($contact['business_address']) && is_scalar($contact['business_address']) && trim((string) $contact['business_address']) !== '') {
                return self::joinAddress($contact, true);
            }

            return XAGIO_MODEL_OCW::xagio_get_location_string();
        }

        /** "3330 Larimer St, Denver, CO 80205". Parts the owner already typed into the address aren't repeated. */
        public static function joinAddress($contact, $with_country)
        {
            $get = function ($key) use ($contact) {
                return isset($contact[$key]) && is_scalar($contact[$key]) ? trim(wp_strip_all_tags((string) $contact[$key]), " \t\n\r,") : '';
            };

            $address = $get('business_address');
            $missing = function ($part) use ($address) {
                return $part !== '' && !preg_match('/(?<![\p{L}\p{N}])' . preg_quote($part, '/') . '(?![\p{L}\p{N}])/iu', $address);
            };

            $parts = $address !== '' ? [$address] : [];
            if ($missing($get('business_city'))) {
                $parts[] = $get('business_city');
            }

            $region = array_filter([$get('business_state'), $get('business_zip')], $missing);
            if ($region) {
                $parts[] = implode(' ', $region);
            }
            if ($with_country && $missing($get('business_country'))) {
                $parts[] = $get('business_country');
            }

            return implode(', ', $parts);
        }

        /** The site's own logo, never one that came with the template. */
        private static function getSiteLogo($kit)
        {
            $id = (int) get_theme_mod('custom_logo');
            if (!$id || !wp_attachment_is_image($id)) {
                return [];
            }
            if (isset($kit['images'][(string) get_post_meta($id, '_elementor_source_image_hash', true)])) {
                return [];
            }
            $url = wp_get_attachment_url($id);

            return $url ? ['id' => $id, 'url' => $url] : [];
        }

        // ------------------------------------------------------------------ template kit

        /** Reads a kit zip. Returns false when it can't be read. */
        public static function readKit($file)
        {
            if (!is_file($file) || !class_exists('ZipArchive')) {
                return false;
            }
            $zip = new ZipArchive();
            if ($zip->open($file) !== true) {
                return false;
            }

            $documents = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (preg_match('~(?:^|/)(?:templates/[^/]+|content/[^/]+/[^/]+)\.json$~', $name)) {
                    $documents[] = json_decode((string) $zip->getFromIndex($i), true);
                }
            }
            $zip->close();

            return $documents ? self::buildKit($documents) : false;
        }

        /** elements: the original settings by element id, which stay the same on import and when a page is copied. */
        public static function buildKit($documents)
        {
            $kit = ['elements' => [], 'images' => [], 'tokens' => []];

            foreach ($documents as $document) {
                if (is_array($document)) {
                    self::collect(isset($document['content']) ? $document['content'] : $document, '', $kit);
                }
            }

            // Longest first, so that "+1 616 123 4567" goes before "616 123 4567"
            uksort($kit['tokens'], function ($a, $b) {
                return strlen($b) - strlen($a);
            });

            return $kit;
        }

        private static function collect($node, $icon, &$kit)
        {
            if (!is_array($node) || self::isForm($node)) {
                return;
            }
            $icon = self::iconOf($node, $icon);
            if (isset($node['elType'], $node['id'])) {
                $kit['elements'][(string) $node['id']] = [
                    'widgetType' => isset($node['widgetType']) ? $node['widgetType'] : '',
                    'settings'   => isset($node['settings']) && is_array($node['settings']) ? $node['settings'] : [],
                ];
            }

            foreach ($node as $key => $value) {
                if (is_array($value)) {
                    self::collect($value, $icon, $kit);
                    continue;
                }
                if (!is_string($value) || $value === '') {
                    continue;
                }

                if ($key === 'url') {
                    if (preg_match('/\.(?:png|jpe?g|webp|svg|gif)$/i', $value)) {
                        $kit['images'][sha1($value)] = $value;
                    }
                } else if (in_array($key, self::$text_keys, true)) {
                    $plain = self::normalize($value);

                    if (self::isAddress($plain, $icon)) {
                        // Only an address that can't be mistaken for normal text is looked for inside AI text
                        if (preg_match('/\d/', $plain) && preg_match(self::STREET, $plain) && strlen($plain) >= 12) {
                            $kit['tokens'][$plain] = 'address';
                        }
                        continue;
                    }
                    if (preg_match_all(self::EMAIL, $plain, $m)) {
                        foreach ($m[0] as $token) {
                            $kit['tokens'][$token] = 'email';
                        }
                    }
                    foreach (self::findPhones($plain) as $token) {
                        $kit['tokens'][$token] = 'phone';
                    }
                }
            }
        }

        // ------------------------------------------------------------------ one page or template

        /**
         * @param array $data    decoded _elementor_data
         * @param array $context written: see findWritten(), type: Elementor template type, logo: id and url
         */
        public static function applyToData($data, $profile, $kit, $context = [])
        {
            $context += ['written' => [], 'element' => '', 'type' => '', 'logo' => [], 'color' => [], 'colors' => [], 'background' => ''];

            return self::walk($data, [], '', $profile, $kit, $context);
        }

        /** $original: the same part of the kit, empty for what isn't from the kit. */
        private static function walk($node, $original, $icon, $profile, $kit, $context)
        {
            // Form fields have labels like "Business Name", and their recipients belong to XAGIO_FORMFIX
            if (!is_array($node) || self::isForm($node)) {
                return $node;
            }

            if (isset($node['elType'], $node['id'])) {
                $context['element'] = (string) $node['id'];
                $original           = isset($kit['elements'][$context['element']]) ? $kit['elements'][$context['element']] : [];
                if ($original && $original['widgetType'] !== (isset($node['widgetType']) ? $node['widgetType'] : '')) {
                    $original = [];
                }
            }

            if ($original && isset($node['widgetType'], $node['settings']) && $node['widgetType'] === 'image' && is_array($node['settings'])) {
                $logo = self::replaceLogo($node, $original['settings'], $profile, $kit, $context);
                if ($logo !== null) {
                    return $logo;
                }
            }

            if (isset($node['elType'], $node['settings']) && $node['elType'] !== 'widget' && is_array($node['settings'])) {
                $context['background'] = self::findBackground($node['settings'], $context);
            }

            // The row the logo is in: a dark bar above it has other colours
            if (isset($node['elType'], $node['elements']) && in_array($node['elType'], ['section', 'container'], true)) {
                $color = self::findTextColor($node, ['nav-menu', 'mega-menu']) ?: self::findTextColor($node);
                if ($color) {
                    $context['color'] = $color;
                }
            }

            $icon = self::iconOf($node, $icon);
            $node = self::setSocialLink($node, $original, $icon, $profile);

            foreach ($node as $key => $value) {
                if (is_array($value)) {
                    $new = self::walk($value, self::originalOf($original, $key, $value), $icon, $profile, $kit, $context);
                    if ($key === 'icon_list' && $new !== $value) {
                        $new = self::withoutRepeats($value, $new);
                    }
                    $node[$key] = $new;
                    continue;
                }
                if (!is_string($value) || $value === '') {
                    continue;
                }

                $was = isset($original[$key]) && is_string($original[$key]) ? $original[$key] : null;
                if ($key === 'url') {
                    if ($was !== null && trim($was) === trim($value)) {
                        $node[$key] = self::contactUrl($value, $profile);
                    }
                } else if ($key === 'address') {
                    if ($profile['map'] !== '' && $was !== null && self::normalize($was) === self::normalize($value)) {
                        $node[$key] = $profile['map'];
                    }
                } else if (in_array($key, self::$text_keys, true)) {
                    if ($was !== null && self::isSameText($was, $value)) {
                        $node[$key] = self::replaceText($value, $icon, $profile);
                    } else if (isset($context['written'][self::writtenKey($context['element'], $value)])) {
                        $node[$key] = self::replaceTokens($value, $profile, $kit);
                    }
                }
            }

            return $node;
        }

        /** Items of a list are found by their id: the owner may have added, removed or moved some. */
        private static function originalOf($original, $key, $value)
        {
            if (isset($value['_id'])) {
                foreach ($original as $item) {
                    if (isset($item['_id']) && $item['_id'] === $value['_id']) {
                        return $item;
                    }
                }
                return [];
            }

            return isset($original[$key]) && is_array($original[$key]) ? $original[$key] : [];
        }

        /** The same words, and no link the template doesn't have there. */
        private static function isSameText($original, $text)
        {
            return self::normalize($original) === self::normalize($text) && !array_diff(self::findLinks($text), self::findLinks($original));
        }

        private static function findLinks($html)
        {
            preg_match_all('/href\s*=\s*["\']([^"\']*)/i', $html, $m);

            return array_map(function ($url) {
                return trim(html_entity_decode($url, ENT_QUOTES, 'UTF-8'));
            }, $m[1]);
        }

        /** A text that is still the template's own. */
        public static function replaceText($html, $icon, $profile)
        {
            $plain = self::normalize($html);

            if (self::isAddress($plain, $icon)) {
                $html = self::replaceAddress($html, $profile['address']);
            }

            // "camera installer@info.com", "Info@your domain.com"
            if ($profile['email'] !== '' && preg_match('/^(?!e-?mail)(?:\w+ [\w.\-]+@[\w\-]+|[\w.\-]+@[\w\-]+ [\w\-]+)\.\w+$/iu', $html)) {
                return esc_html($profile['email']);
            }

            return self::eachTextPart($html, function ($text) use ($profile) {
                if ($profile['email'] !== '') {
                    $text = self::swap(self::EMAIL, $text, function () use ($profile) {
                        return esc_html($profile['email']);
                    });
                }
                if ($profile['phone'] !== '') {
                    $numbers = [];
                    $text    = self::swap(self::PHONE, $text, function ($m) use ($profile, &$numbers) {
                        if (!self::isPhone($m[0]) || self::digits($m[0]) === self::digits($profile['phone'])) {
                            return $m[0];
                        }
                        $numbers[self::digits($m[0])] = true;
                        return esc_html(count($numbers) > 1 && $profile['phone_alt'] !== '' ? $profile['phone_alt'] : $profile['phone']);
                    });
                }
                if ($profile['name'] !== '') {
                    $text = self::swap(self::NAME, $text, function () use ($profile) {
                        return esc_html($profile['name']);
                    });
                }
                return $text;
            }, $profile);
        }

        /** A text the AI has written: only the template's own phone, email and address in it are replaced. */
        private static function replaceTokens($html, $profile, $kit)
        {
            return self::eachTextPart($html, function ($text) use ($profile, $kit) {
                foreach ($kit['tokens'] as $token => $field) {
                    $token = (string) $token;
                    if ($profile[$field] === '' || strpos($text, $token) === false) {
                        continue;
                    }
                    $text = self::swap('/(?<![\w@.+])' . preg_quote($token, '/') . '(?![\w@])/u', $text, function () use ($profile, $field) {
                        return esc_html($profile[$field]);
                    });
                }
                return $text;
            }, $profile, function ($url) use ($kit) {
                $url = trim(html_entity_decode($url, ENT_QUOTES, 'UTF-8'));
                foreach ($kit['tokens'] as $token => $field) {
                    if ($field === 'phone' && self::digits($token) === self::digits($url) && !preg_match('/^mailto:/i', $url)
                        || $field === 'email' && strcasecmp('mailto:' . $token, $url) === 0) {
                        return true;
                    }
                }
                return false;
            });
        }

        /** Runs $replace on the text between the tags, and fixes the call and email links in the tags that $is_ours accepts. */
        private static function eachTextPart($html, $replace, $profile, $is_ours = null)
        {
            $parts = preg_split('/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
            $out   = '';
            foreach ($parts as $part) {
                if ($part !== '' && $part[0] === '<') {
                    $out .= self::swap('/(href\s*=\s*["\'])\s*((?:tel|sms|mailto):[^"\']*)/i', $part, function ($m) use ($profile, $is_ours) {
                        return $is_ours && !$is_ours($m[2]) ? $m[0] : $m[1] . esc_attr(self::contactUrl($m[2], $profile));
                    });
                } else {
                    $out .= $replace($part);
                }
            }

            // Two numbers in one field and only one in the profile: show it once
            foreach (['phone', 'email'] as $field) {
                if ($profile[$field] === '' || $out === $html) {
                    continue;
                }
                $value = preg_quote(esc_html($profile[$field]), '/');
                $out   = self::swap('/(' . $value . ')((?:(?:\s|&nbsp;|<[^>]*>|[,|\/])+' . $value . ')+)/iu', $out, function ($m) {
                    // Only whole elements may go with it
                    $open  = preg_match_all('/<(?!br|\/)[^>]*>/i', $m[2]);
                    $close = preg_match_all('/<\/[^>]*>/', $m[2]);
                    return $open === $close ? $m[1] : $m[0];
                });
            }

            return $out;
        }

        private static function replaceAddress($html, $address)
        {
            if ($address === '') {
                return $html;
            }

            $parts  = preg_split('/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
            $behind = '/[\s.,]*(?:\b(?:mon|open|phone|email|tel)\b|[+(]?\d{3}[)\s\-]+\d{3}[\s\-]\d{4}|[\w.+\-]+@)/iu';
            $done   = false;
            $breaks = [];

            foreach ($parts as $i => $part) {
                if ($part === '' || self::normalize($part) === '') {
                    if (preg_match('/^<br/i', $part)) {
                        $breaks[] = $i;
                    }
                    continue;
                }

                // "Find us at - ", "Address: " in front, opening hours, phone or email behind
                preg_match('/^\s*(?:(?:find us at|located at|address)\b[\s:\-–]*)?/iu', $part, $lead);
                $lead = isset($lead[0]) ? $lead[0] : '';
                $rest = substr($part, strlen($lead));
                if (trim($rest) === '') {
                    continue;
                }

                $end = '';
                if (preg_match($behind, $rest, $m, PREG_OFFSET_CAPTURE)) {
                    $end  = substr($rest, $m[0][1]);
                    $rest = substr($rest, 0, $m[0][1]);
                }

                if (!$done) {
                    $parts[$i] = $lead . esc_html($address) . $end;
                    $done      = true;
                } else if (trim($rest) !== '') {
                    // The next line of the old address goes together with its line break
                    foreach ($breaks as $break) {
                        $parts[$break] = '';
                    }
                    $parts[$i] = $end;
                }
                $breaks = [];
                if ($end !== '') {
                    break;
                }
            }

            return rtrim(implode('', $parts));
        }

        private static function contactUrl($url, $profile)
        {
            if (preg_match('/^\s*(tel|sms):/i', $url, $m) && self::digits($profile['phone']) !== '') {
                $plus = strpos(ltrim($profile['phone']), '+') === 0 ? '+' : '';
                return strtolower($m[1]) . ':' . $plus . self::digits($profile['phone']);
            }
            if (preg_match('/^\s*mailto:/i', $url) && is_email($profile['email'])) {
                return 'mailto:' . $profile['email'];
            }

            return $url;
        }

        /** The template's social icons have no link or "#". Only its own icons get one, and only while they are as they were. */
        private static function setSocialLink($node, $original, $icon, $profile)
        {
            if (!$original || self::iconOf($original, '') !== $icon) {
                return $node;
            }
            if (isset($node['widgetType']) || !(isset($node['social_icon']) || isset($node['selected_icon'], $node['text']))) {
                return $node;
            }
            if (!preg_match('/\bfa-(facebook|youtube|instagram|linkedin|x-twitter|twitter|tiktok|pinterest)(?:-[a-z]{1,6})?$/', $icon, $m)) {
                return $node;
            }

            $network = self::$social_icons[$m[1]];
            $link    = isset($node['link']) && is_array($node['link']) ? $node['link'] : [];
            $url     = isset($link['url']) ? trim((string) $link['url']) : '';
            if (empty($profile['social'][$network]) || ($url !== '' && $url !== '#') || $url !== self::linkOf($original)) {
                return $node;
            }

            $node['link'] = array_merge(['is_external' => 'true', 'nofollow' => ''], $link, ['url' => $profile['social'][$network]]);

            return $node;
        }

        private static function linkOf($settings)
        {
            return isset($settings['link']['url']) && is_scalar($settings['link']['url']) ? trim((string) $settings['link']['url']) : '';
        }

        /** Two phone numbers in the template's list and one in the profile would be the same line twice. */
        private static function withoutRepeats($old, $new)
        {
            $seen = [];
            foreach ($new as $i => $item) {
                if (!isset($item['text'], $old[$i]['text'])) {
                    continue;
                }
                $text = self::normalize($item['text']);
                if (isset($seen[$text]) && $item['text'] !== $old[$i]['text']) {
                    unset($new[$i]);
                }
                $seen[$text] = true;
            }

            return array_values($new);
        }

        // ------------------------------------------------------------------ logo

        /** The site's logo, or the business name as text. Null when this image isn't the template's logo. */
        private static function replaceLogo($node, $original, $profile, $kit, $context)
        {
            $settings = $node['settings'];
            $image    = isset($settings['image']) && is_array($settings['image']) ? $settings['image'] : [];
            $url      = isset($image['url']) ? (string) $image['url'] : '';
            $source   = isset($original['image']['url']) ? (string) $original['image']['url'] : '';

            // The import makes a copy of the picture and notes where it is from
            if ($url !== $source && (empty($image['id']) || (string) get_post_meta((int) $image['id'], '_elementor_source_image_hash', true) !== sha1($source))) {
                return null;
            }
            if ($source === '' || !self::isTemplateLogo(basename($source), $settings, $context['type'])) {
                return null;
            }

            if ($context['logo']) {
                $node['settings']['image'] = array_merge($image, $context['logo']);
                return $node;
            }
            if ($profile['name'] === '') {
                return null;
            }

            $align = [];
            foreach ($settings as $key => $value) {
                if (preg_match('/^align(?:_|$)/', $key)) {
                    $align[$key] = $value;
                }
            }
            $keep = [];
            foreach ($settings as $key => $value) {
                // Position on the page (the advanced tab) and what happens on phones
                if (strpos($key, '_') === 0 && !in_array($key, ['__globals__', '__dynamic__'], true) || strpos($key, 'hide_') === 0) {
                    $keep[$key] = $value;
                }
            }

            $link = ['url' => home_url('/'), 'is_external' => '', 'nofollow' => ''];
            if (self::linkOf($settings) !== '' && self::linkOf($settings) !== self::linkOf($original)) {
                $link = $settings['link'];
            }

            $heading = $keep + $align + [
                'title'                  => esc_html($profile['name']),
                'header_size'            => 'div',
                'link'                   => $link,
                'typography_typography'  => 'custom',
                'typography_font_size'   => ['unit' => 'px', 'size' => 24, 'sizes' => []],
                'typography_font_weight' => '700',
                'typography_line_height' => ['unit' => 'em', 'size' => 1.2, 'sizes' => []],
            ];
            $heading += self::readableColor($context);

            $node['widgetType'] = 'heading';
            $node['settings']   = $heading;

            return $node;
        }

        public static function isTemplateLogo($file, $settings, $type)
        {
            $link = isset($settings['link']['url']) ? trim((string) $settings['link']['url']) : '';
            $home = $link === '/' || (isset($settings['__dynamic__']['link']) && strpos((string) $settings['__dynamic__']['link'], 'name="site-url"') !== false);

            if ($type === 'header' && $home) {
                return true;
            }

            $named = (bool) preg_match('/logo|business-name|^demo-/i', $file);

            return $named && ($home || $type === 'header' || $type === 'footer');
        }

        /** The colour of the menu or of the text beside the logo, so the name is readable on that background. */
        private static function findTextColor($node, $widgets = [])
        {
            static $keys = ['color_menu_item', 'text_color', 'title_color'];

            if (!is_array($node)) {
                return [];
            }
            if (isset($node['widgetType'], $node['settings']) && is_array($node['settings']) && (!$widgets || in_array($node['widgetType'], $widgets, true))) {
                foreach ($keys as $key) {
                    if (!empty($node['settings']['__globals__'][$key])) {
                        return ['__globals__' => ['title_color' => $node['settings']['__globals__'][$key]]];
                    }
                    if (!empty($node['settings'][$key]) && is_string($node['settings'][$key])) {
                        return ['title_color' => $node['settings'][$key]];
                    }
                }
            }
            foreach ($node as $value) {
                $color = self::findTextColor($value, $widgets);
                if ($color) {
                    return $color;
                }
            }

            return [];
        }

        /** The background colour here as #rrggbb, '' when it is not known (a picture, a gradient, see-through). */
        private static function findBackground($settings, $context)
        {
            $kind = isset($settings['background_background']) ? $settings['background_background'] : '';
            if (!empty($settings['background_image']['url']) || in_array($kind, ['gradient', 'video', 'slideshow'], true)) {
                return '';
            }

            $color = self::toHex($settings, 'background_color', $context['colors']);

            return $color === null ? $context['background'] : $color;
        }

        /** The colour found beside the logo, or white / near-black when that can't be read on a known background. */
        private static function readableColor($context)
        {
            $color = $context['color'];
            if ($context['background'] === '') {
                return $color;
            }

            $text = self::toHex($color, 'title_color', $context['colors']);
            // Without a colour of its own a heading takes the site's primary one
            if ($text === null && isset($context['colors']['primary'])) {
                $text = self::toHex(['title_color' => $context['colors']['primary']], 'title_color', []);
            }
            if ($text !== null && $text !== '' && self::contrast($text, $context['background']) >= 3) {
                return $color;
            }
            if ($text === '') {
                return $color;
            }

            $white = self::contrast('#ffffff', $context['background']);

            return ['title_color' => $white >= self::contrast('#111111', $context['background']) ? '#FFFFFF' : '#111111'];
        }

        /** @return string|null #rrggbb, '' for a colour that can't be compared, null when none is set */
        private static function toHex($settings, $key, $colors)
        {
            $value = isset($settings[$key]) && is_string($settings[$key]) ? $settings[$key] : '';
            if (!empty($settings['__globals__'][$key])) {
                $id    = preg_match('/[?&]id=(\w+)/', (string) $settings['__globals__'][$key], $m) ? $m[1] : '';
                $value = isset($colors[$id]) ? (string) $colors[$id] : '?';
            }
            if ($value === '') {
                return null;
            }
            if (preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])$/i', $value, $m)) {
                return strtolower('#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3]);
            }
            if (preg_match('/^(#[0-9a-f]{6})(ff)?$/i', $value, $m)) {
                return strtolower($m[1]);
            }
            // Fully see-through: whatever is behind it counts
            if (preg_match('/^#[0-9a-f]{6}00$/i', $value)) {
                return null;
            }

            return '';
        }

        /** WCAG contrast of two #rrggbb colours, 1 to 21. */
        private static function contrast($a, $b)
        {
            $light = [];
            foreach ([$a, $b] as $color) {
                $sum = 0;
                foreach ([1 => 0.2126, 3 => 0.7152, 5 => 0.0722] as $at => $weight) {
                    $part = hexdec(substr($color, $at, 2)) / 255;
                    $sum += $weight * ($part <= 0.03928 ? $part / 12.92 : pow(($part + 0.055) / 1.055, 2.4));
                }
                $light[] = $sum + 0.05;
            }

            return max($light) / min($light);
        }

        /** The site's global Elementor colours: id => colour. */
        private static function getSiteColors()
        {
            $settings = get_post_meta((int) get_option('elementor_active_kit'), '_elementor_page_settings', true);
            $colors   = [];
            foreach (['system_colors', 'custom_colors'] as $list) {
                if (!is_array($settings) || empty($settings[$list]) || !is_array($settings[$list])) {
                    continue;
                }
                foreach ($settings[$list] as $color) {
                    if (isset($color['_id'], $color['color']) && is_string($color['color'])) {
                        $colors[$color['_id']] = $color['color'];
                    }
                }
            }

            return $colors;
        }

        // ------------------------------------------------------------------ helpers

        public static function isAddress($plain, $icon)
        {
            if ($plain === '' || strlen($plain) > 160 || strpos($plain, '[') !== false) {
                return false;
            }
            // Next to a map icon there can also be a phone number or an email
            if (!preg_match('/\p{L}{2}/u', (string) preg_replace([self::PHONE, self::EMAIL], '', $plain))) {
                return false;
            }

            $number = (bool) preg_match('/\d/', $plain);
            $street = (bool) preg_match(self::STREET, $plain);

            if (preg_match('/fa-(?:map|location)(?!.*leaf)/i', $icon)) {
                return ($number && !preg_match('/^\D*\d$/', $plain)) || (bool) preg_match(self::PLACE, $plain);
            }

            if (preg_match('/^(?:\d{2,5},? California\b[\w\s,.]{0,12}|[A-Z]\w+ (?:st|street)\b[.,]* California\W*)$/iu', $plain)) {
                return true;
            }

            // Without the icon: a number and a street, and not a sentence
            return $number && $street && strlen($plain) < 130 && !preg_match('/\b(?:we|our|your|with|the|and|services?|should|years)\b/i', $plain);
        }

        private static function findPhones($plain)
        {
            return preg_match_all(self::PHONE, $plain, $m) ? array_filter($m[0], ['XAGIO_MODEL_TEMPLATE_PROFILE', 'isPhone']) : [];
        }

        public static function isPhone($text)
        {
            $digits = strlen(self::digits($text));

            // Opening hours (10.00-22.00) and years (2020 - 2025) look similar
            return $digits >= 7 && $digits <= 15
                && !preg_match('/^\d{1,2}\.\d\d\s*[\-–]\s*\d{1,2}\.\d\d$/u', trim($text))
                && !preg_match('/^(?:19|20)\d\d\s*[\-–]\s*(?:19|20)\d\d$/u', trim($text))
                && !preg_match('/^\d+\.\d+$/', trim($text));
        }

        private static function digits($text)
        {
            return (string) preg_replace('/\D/', '', $text);
        }

        /** preg_replace_callback that never loses the text when a pattern fails (broken UTF-8). */
        private static function swap($pattern, $text, $callback)
        {
            $new = preg_replace_callback($pattern, $callback, $text);

            return is_string($new) ? $new : $text;
        }

        private static function normalize($text)
        {
            $text = html_entity_decode((string) preg_replace('/<[^>]*>/', ' ', $text), ENT_QUOTES, 'UTF-8');
            $new  = preg_replace('/[\s\x{00A0}\x{200B}\x{FEFF}]+/u', ' ', $text);

            return trim(is_string($new) ? $new : $text);
        }

        private static function isForm($node)
        {
            return isset($node['widgetType']) && $node['widgetType'] === 'form';
        }

        private static function iconOf($node, $icon)
        {
            foreach (['selected_icon', 'social_icon', 'icon'] as $key) {
                if (isset($node[$key])) {
                    $value = is_array($node[$key]) && isset($node[$key]['value']) ? $node[$key]['value'] : $node[$key];
                    return is_string($value) ? $value : '';
                }
            }

            return $icon;
        }
    }
}
