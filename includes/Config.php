<?php

namespace UAMS_Search;

/** Reads the plugin's settings and the sites and scopes they choose. */
final class Config
{
    /**
     * The default value of every setting. A setting's default also fixes its type.
     *
     * @return array<string, mixed> Setting names and default values.
     */
    public static function defaults(): array
    {
        // An environment type is plain text, so a loose comparison with these names matches only when the strict one does.
        // @pest-mutate-ignore:TrueToFalse
        $preview = \function_exists('wp_get_environment_type') && \in_array(wp_get_environment_type(), ['local', 'development', 'staging'], true);

        return [
            'enabled' => false, 'live' => true, 'logging' => true,
            'preview_noindex' => $preview,
            'results_per_page' => 20,
            'sites' => null, 'related_provider_weight' => 0.25,
            'weights' => ['title' => 5, 'terms' => 3, 'fields' => 2, 'content' => 1, 'pdf' => 1],
            'types' => ['provider' => 1.5, 'expertise' => 1.3, 'location' => 1.2, 'condition' => 1.0, 'treatment' => 1.0, 'page' => 1.0, 'post' => 0.8, 'attachment' => 0.8],
            'fields' => [
                'provider' => array_fill_keys(['physician_first_name', 'physician_middle_name', 'physician_last_name', 'physician_full_name', 'physician_medium_name', 'physician_clinical_bio', 'physician_short_clinical_bio', 'physician_clinical_focus', 'physician_research_interests', 'physician_additional_info'], 1),
                'location' => array_fill_keys(['location_about', 'location_short_desc', 'location_description', 'location_address_1', 'location_address_2', 'location_city', 'location_state', 'location_zip', 'location_abbreviation', 'location_web_name', 'location_parking', 'location_direction'], 1),
                'expertise' => ['post_excerpt' => 1, 'expertise_alternate_names' => 1],
            ],
            'taxonomies' => [
                'provider' => array_fill_keys(['condition', 'treatment', 'service_line', 'degree', 'language', 'clinical_title', 'affiliation'], 1),
                'location' => array_fill_keys(['service_line', 'language', 'region', 'building', 'parking'], 1),
                'expertise' => [], 'page' => [], 'post' => ['category' => 1, 'post_tag' => 1],
            ],
            'stopwords' => [], 'synonyms' => [],
            'pdf' => true, 'pdf_max_mb' => 20, 'pdf_timeout' => 30, 'pdf_parent' => false,
            'extract_warn_seconds' => 5, 'phrase_bonus' => 5, 'recency' => 0.15,
        ];
    }

    /**
     * The whole normalized settings array, for code that writes it back. Readers use `flag()`, `number()`, `section()`, `entry()` or `chosen_sites()`.
     *
     * @return array<mixed> The saved settings over the defaults, as filtered by `uams_search_config`.
     */
    public static function get(): array
    {
        // Read the saved settings, apply the defaults and the filter, and fix the types
        $saved = get_site_option('uams_search_settings', []);

        return self::normalize(Filters::array('uams_search_config', array_replace(self::defaults(), \is_array($saved) ? $saved : [])));
    }

    /**
     * A WordPress option as a string, or `$default` when the stored value is not one.
     *
     * @param  string  $name  Option name.
     * @param  string  $default  Value to use when the option is not a non-empty string.
     */
    public static function option_string(
        string $name,
        string $default
    ): string {
        $value = get_option($name, $default);

        return \is_string($value) && $value !== '' ? $value : $default;
    }

    /**
     * A WordPress option as a boolean, or `$default` when the stored value is not scalar.
     *
     * @param  string  $name  Option name.
     * @param  bool  $default  Value to use when the option is not scalar.
     */
    public static function option_flag(
        string $name,
        bool $default
    ): bool {
        $value = get_option($name, $default);

        // The return type turns a scalar into the same boolean, so the cast changes no result.
        // @pest-mutate-ignore:RemoveBooleanCast
        return \is_scalar($value) ? (bool) $value : $default;
    }

    /**
     * One boolean setting.
     *
     * @param  string  $key  Setting name.
     * @return bool False when the setting does not exist.
     */
    public static function flag(string $key): bool
    {
        return (bool) (self::get()[$key] ?? false);
    }

    /**
     * One numeric setting.
     *
     * @param  string  $key  Setting name.
     * @return float Zero when the setting does not exist.
     */
    public static function number(string $key): float
    {
        return Cast::float(self::get()[$key] ?? 0);
    }

    /**
     * A weight limited to 0 to 100.
     *
     * @param  mixed  $value  A submitted or configured weight.
     * @return float The number limited to 0 to 100, or 0 when it is not a finite number.
     */
    public static function weight(mixed $value): float
    {
        // Anything but a number or numeric text weighs nothing
        if (! \is_scalar($value) || ! is_numeric($value)) {
            return 0;
        }

        // `is_finite()` and the return type read numeric text as the same number, so the cast changes no result.
        // owner: @joshdaugherty, review: 2027-01-24
        // @pest-mutate-ignore:RemoveDoubleCast
        $weight = (float) $value;

        return is_finite($weight) ? max(0, min(100, $weight)) : 0;
    }

    /**
     * One list or map setting, such as `types` or `stopwords`.
     *
     * @param  string  $key  Setting name.
     * @return array<mixed>
     */
    public static function section(string $key): array
    {
        $value = self::get()[$key] ?? [];

        return \is_array($value) ? $value : [];
    }

    /**
     * One named entry of a map setting, such as the field weights for one post type, as an array.
     *
     * @param  string  $key  Setting name.
     * @param  string  $name  Entry key within the setting.
     * @return array<mixed>
     */
    public static function entry(
        string $key,
        string $name
    ): array {
        $value = self::section($key)[$name] ?? [];

        return \is_array($value) ? $value : [];
    }

    /**
     * The sites chosen in the settings, or null when every public site is searched.
     *
     * @return list<int>|null
     */
    public static function chosen_sites(): ?array
    {
        $value = self::get()['sites'] ?? null;

        return \is_array($value) ? array_values(array_map(Cast::int(...), $value)) : null;
    }

    /**
     * Gives every known setting the type of its default, so a saved option or a filter that returns the wrong type
     * cannot reach a caller. `sites` stays null (every public site) or a list.
     *
     * @param  array<mixed>  $config
     * @return array<mixed> The settings with each value cast to the type of its default.
     */
    private static function normalize(array $config): array
    {
        // Cast each known setting to the type of its default
        foreach (self::defaults() as $key => $default) {
            $value = $config[$key] ?? $default;
            if ($default === null) {
                $config[$key] = \is_array($value) ? $value : null;
            } elseif (\is_bool($default)) {
                $config[$key] = \is_scalar($value) ? (bool) $value : $default;
            } elseif (\is_int($default) || \is_float($default)) {
                // Adding zero turns numeric text into a number; subtracting zero does the same.
                // @pest-mutate-ignore:PlusToMinus
                $config[$key] = is_numeric($value) ? $value + 0 : $default;
            } else {
                $config[$key] = \is_array($value) ? $value : $default;
            }
        }

        return $config;
    }

    /**
     * The number of results per page.
     *
     * @param  mixed  $value  A requested size; the `results_per_page` setting (or 20) when null.
     * @return int The size limited to 1 to 100, or 20 when it is not a usable number.
     */
    public static function page_size(mixed $value = null): int
    {
        // Fall back to the configured size
        $value ??= self::number('results_per_page') ?: 20;

        // The finite check converts numeric text the same way without its cast, and the return type truncates a number the same way as the integer cast.
        // @pest-mutate-ignore:RemoveDoubleCast,RemoveIntegerCast
        return \is_scalar($value) && is_numeric($value) && is_finite((float) $value) ? max(1, min(100, (int) $value)) : 20;
    }

    /**
     * The sites a search may return results from.
     *
     * @return list<int> Site IDs. Sites that discourage indexing are included for a signed-in visitor or WP-CLI when
     *                   `preview_noindex` is on.
     */
    public static function public_sites(): array
    {
        // Include sites that discourage indexing when previewing
        $preview = self::flag('preview_noindex') && ((\defined('WP_CLI') && WP_CLI) || is_user_logged_in());

        return self::site_ids($preview);
    }

    /**
     * The sites the indexer covers.
     *
     * @return list<int> Site IDs. Sites that discourage indexing are included when `preview_noindex` is on.
     */
    public static function index_sites(): array
    {
        return self::site_ids(self::flag('preview_noindex'));
    }

    /**
     * The IDs of the sites on the network, leaving out archived, spam and deleted sites.
     *
     * @param  bool  $include_noindex  Whether to include sites that discourage search engines.
     * @return list<int> Site IDs.
     */
    public static function site_ids(bool $include_noindex): array
    {
        // Use the current site on a single site
        if (! is_multisite()) {
            return [get_current_blog_id()];
        }

        // Query the network's sites
        $args = ['fields' => 'ids', 'number' => 0, 'archived' => 0, 'spam' => 0, 'deleted' => 0];
        if (! $include_noindex) {
            $args['public'] = 1;
        }

        // `get_sites()` returns a list, so its keys are already sequential.
        // @pest-mutate-ignore:UnwrapArrayValues
        return array_values(array_map(Cast::int(...), get_sites($args)));
    }

    /**
     * The sites a search with a scope covers.
     *
     * @param  string  $scope  `site` for the current site alone, otherwise every site the settings include.
     * @param  int  $site  The current site's ID.
     * @return list<int> Site IDs.
     */
    public static function sites(
        string $scope,
        int $site
    ): array {
        // Search the current site alone when it is public
        $public = self::public_sites();
        if ($scope === 'site') {
            // Both sides are integers (`site_ids()` casts each ID), so the strict comparison reads the same as a loose one.
            // @pest-mutate-ignore:TrueToFalse
            return \in_array($site, $public, true) ? [$site] : [];
        }

        // Search the chosen sites, or every public site when none are chosen
        $chosen = self::chosen_sites();

        return $chosen === null ? $public : array_values(array_intersect($public, $chosen));
    }

    /**
     * The names of the content types in the type filter, keyed by post type. They match the UAMS Statamic site; a type with no entry here keeps its WordPress name, and the `uams_search_type_labels` filter can rename any of them.
     *
     * @return array<string, string>
     */
    public static function type_labels(): array
    {
        $labels = ['provider' => 'People', 'expertise' => 'Clinical Areas of Expertise', 'location' => 'Clinical Locations', 'post' => 'News', 'attachment' => 'PDFs'];

        // A filter can return anything, so each label reads as text
        $text = [];
        foreach (Filters::array('uams_search_type_labels', $labels) as $type => $label) {
            $text[Cast::string($type)] = Cast::string($label);
        }

        return $text;
    }

    /**
     * The label above each result, keyed by post type. A type with no entry gets none. The `uams_search_result_labels` filter can change or add any of them.
     *
     * @return array<string, string>
     */
    public static function result_labels(): array
    {
        $labels = ['provider' => 'Person', 'location' => 'Clinical Location', 'expertise' => 'Area of Expertise', 'condition' => 'Condition', 'treatment' => 'Treatment or Procedure', 'post' => 'News', 'page' => 'Page', 'attachment' => 'PDF'];

        // A filter can return anything, so each label reads as text
        $text = [];
        foreach (Filters::array('uams_search_result_labels', $labels) as $type => $label) {
            $text[Cast::string($type)] = Cast::string($label);
        }

        return $text;
    }

    /**
     * Whether searching all UAMS websites through Google is offered on this site.
     */
    public static function google_enabled(): bool
    {
        // The block is off until someone turns it on, because its script cannot carry Subresource Integrity; a settings integration can override this filter.
        return (bool) apply_filters('uams_search_google_enabled', self::option_flag('uams_search_google', false));
    }

    /**
     * The scopes this site offers, in order, each with its label. `site` is this site alone, `install` every site the network settings include, `all` every UAMS website through Google.
     *
     * The root site of a subdirectory network sees its own scope as `install`, labeled `This site`, because its children are part of the site a visitor thinks they are on.
     *
     * @param  bool  $google  Whether to leave out `all` where Google results are switched off for this site.
     * @return array<string, string>
     */
    public static function scope_options(bool $google = true): array
    {
        // Choose the labels for this site and its network
        if (is_multisite() && ! is_subdomain_install()) {
            $options = is_main_site() ? ['install' => 'This site'] : ['site' => 'This site', 'install' => 'All of '.Cast::string(get_blog_option(get_main_site_id(), 'blogname'))];
        } else {
            $options = ['site' => 'This site'];
        }

        // Offer the Google scope
        if (! $google || self::google_enabled()) {
            $options['all'] = 'All UAMS websites';
        }

        return $options;
    }

    /**
     * The scope to search with: the requested one when this site offers it, otherwise the site's default, otherwise the first option.
     *
     * @param  mixed  $value  The requested scope.
     * @return string `site`, `install` or `all`.
     */
    public static function scope(mixed $value = null): string
    {
        // Use the requested scope when offered
        $options = array_keys(self::scope_options());
        // The option keys are plain words, which a string matches loosely only when it matches strictly.
        // @pest-mutate-ignore:TrueToFalse
        if (\is_string($value) && \in_array($value, $options, true)) {
            return $value;
        }

        // Use the site's default scope when offered, otherwise the first option
        $default = self::option_string('uams_search_scope', 'site');

        // The same holds for the saved default.
        // @pest-mutate-ignore:TrueToFalse
        return \in_array($default, $options, true) ? $default : $options[0];
    }

    /**
     * A hash of the settings that change what the index holds.
     *
     * @return string A SHA-256 hash; a change means the index needs a rebuild.
     */
    public static function fingerprint(): string
    {
        return hash('sha256', Cast::string(wp_json_encode([self::section('fields'), self::section('taxonomies'), self::section('stopwords'), array_keys(self::section('types')), self::flag('pdf'), self::flag('pdf_parent'), self::number('pdf_max_mb'), self::number('pdf_timeout'), self::flag('preview_noindex'), Related::VERSION, FieldText::VERSION, self::number('related_provider_weight')])));
    }

    /**
     * Whether any indexed site was built with different settings.
     *
     * @return bool True when a site's saved fingerprint differs from the current one.
     */
    public static function needs_rebuild(): bool
    {
        // Compare each site's saved fingerprint with the current one
        $fingerprint = self::fingerprint();
        foreach (self::index_sites() as $site) {
            if (get_site_option('uams_search_fingerprint_'.$site) !== $fingerprint) {
                return true;
            }
        }

        return false;
    }
}
