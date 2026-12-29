<?php

namespace UAMS_Search;

use RuntimeException;
use WP_Post;

/**
 * Reads a post and turns it into an index row.
 *
 * @phpstan-type FieldRow array{text: string, weight: float|int, source: string}
 */
final class Extractor
{
    /**
     * Whether a post belongs in the index.
     *
     * @param  WP_Post  $post  The post to check.
     * @return bool False for an unconfigured type, a password-protected or
     *              excluded post, a hidden provider or location, a filter refusal,
     *              a PDF without a viewable parent, or a post that is not viewable.
     */
    public static function eligible(WP_Post $post): bool
    {
        // Refuse unconfigured types, protected posts and excluded posts
        if (! isset(Config::section('types')[$post->post_type]) || $post->post_password !== '' || get_post_meta($post->ID, '_uams_search_exclude', true)) {
            return false;
        }

        // Let a filter refuse the post
        if (! apply_filters('uams_search_include_post', true, $post)) {
            return false;
        }

        // Refuse hidden or unsearchable providers and hidden locations
        if ($post->post_type === 'provider' && get_post_meta($post->ID, 'physician_hidden', true)) {
            return false;
        }

        if ($post->post_type === 'provider' && get_post_meta($post->ID, 'physician_searchable', true) === '0') {
            return false;
        }

        if ($post->post_type === 'location' && get_post_meta($post->ID, 'location_hidden', true)) {
            return false;
        }

        // Accept only public PDFs, with a viewable parent when they have one
        if ($post->post_type === 'attachment') {
            // A status is a non-numeric word, so a loose comparison with these two matches only when the strict one does.
            // @pest-mutate-ignore:TrueToFalse
            if (! Config::flag('pdf') || $post->post_mime_type !== 'application/pdf' || ! \in_array($post->post_status, ['inherit', 'publish'], true)) {
                return false;
            }

            if ($post->post_parent) {
                $parent = get_post($post->post_parent);
                if (! $parent instanceof WP_Post || ! is_post_status_viewable($parent->post_status) || $parent->post_password !== '') {
                    return false;
                }
            }

            return true;
        }

        // Accept any other post that visitors can view
        return is_post_status_viewable($post->post_status) && is_post_type_viewable($post->post_type);
    }

    /**
     * Build a post's index row.
     *
     * @param  WP_Post  $post  The post to index.
     * @param  array<string, mixed>|null  $old  The post's earlier index row, used
     *                                          to reuse PDF text for an unchanged file.
     * @return array<string, mixed> The row: the plain and stemmed text of the
     *                              title, content, fields, terms and PDF, the weighted data, URL and
     *                              dates.
     *
     * @throws RuntimeException When the post's terms cannot be read, or a PDF
     *                          cannot be extracted.
     */
    public static function extract(
        WP_Post $post,
        ?array $old = null
    ): array {
        // Read the configured custom fields
        $fields = [];
        $terms = [];
        $links = [];
        $field_list = Filters::array('uams_search_fields', Config::entry('fields', $post->post_type), $post->post_type);
        foreach ($field_list as $name => $weight) {
            $value = \function_exists('get_field') ? get_field($name, $post->ID, false) : get_post_meta($post->ID, $name, true);
            // Index the labels, titles and names ACF stores as keys and IDs, then let a site change the value last
            $key = get_post_meta($post->ID, '_'.$name, true);
            // `FieldText` reads a key only when it starts with `field_`, so any other text in place of an empty key reads the same.
            // @pest-mutate-ignore:EmptyStringToNotEmpty
            $key = \is_string($key) ? $key : '';
            // Copy the titles of linked posts and the names of linked terms, with the IDs that keep them current
            $links = array_merge($links, Linked::items(FieldText::type($key, $name), $value, max(0, Cast::float($weight))));
            $value = FieldText::readable($value, $key, $name);
            $value = apply_filters('uams_search_field_value', $value, $name, $post);
            self::log_skips($value, $post->ID, $name);
            $fields[$name] = ['text' => Text::flatten($value), 'weight' => max(0, Cast::float($weight)), 'source' => 'fields'];
        }

        // Add the related providers, and the fields saved inside blocks
        /** @var array<string, FieldRow> $fields */
        $fields = array_merge($fields, Related::fields($post), $links);
        $blocks = parse_blocks($post->post_content);
        self::blocks($blocks, $field_list, $fields);
        // Read the names of the configured taxonomy terms
        foreach (Config::entry('taxonomies', $post->post_type) as $taxonomy => $weight) {
            if (! taxonomy_exists($taxonomy)) {
                continue;
            }

            $names = wp_get_object_terms($post->ID, $taxonomy, ['fields' => 'names']);
            if (is_wp_error($names)) {
                throw new RuntimeException($names->get_error_message());
            }

            $terms[$taxonomy] = ['text' => Text::flatten($names), 'weight' => max(0, Cast::float($weight)), 'source' => 'terms'];
        }

        // Build the body text from the blocks
        $body = strip_shortcodes(serialize_blocks($blocks));
        // HTML comments include ACF JSON. Never index it as body text.
        $body = preg_replace('/<!--.*?-->/s', ' ', $body);
        // A failed pattern match returns null; stop rather than index a post with no body
        if ($body === null) {
            throw new RuntimeException('Could not remove the HTML comments from post '.$post->ID.': '.preg_last_error_msg());
        }

        // Assemble the row
        $row = [
            'site_id' => get_current_blog_id(), 'object_id' => $post->ID,
            'object_type' => $post->post_type === 'attachment' ? 'attachment' : 'post', 'post_type' => $post->post_type,
            'title' => Text::plain($post->post_title), 'content' => Text::plain($body),
            'fields' => implode(' ', array_column($fields, 'text')), 'terms' => implode(' ', array_column($terms, 'text')),
            'pdf' => '', 'url' => get_permalink($post), 'published_at' => $post->post_date_gmt === '0000-00-00 00:00:00' ? null : $post->post_date_gmt,
            'modified_at' => $post->post_modified_gmt === '0000-00-00 00:00:00' ? null : $post->post_modified_gmt,
            'indexed_at' => gmdate('Y-m-d H:i:s'), 'status' => 'ready', 'error' => '', 'file_signature' => '', 'file_size' => 0,
        ];
        // Store each weighted source as stemmed text
        $weighted = array_merge(array_values($fields), array_values($terms));
        foreach ($weighted as &$item) {
            $item['stem'] = Text::index($item['text']);
            unset($item['text']);
        } unset($item);
        $row['weighted_data'] = wp_json_encode($weighted);
        // Add the extracted PDF text and the PDF's link
        if ($post->post_type === 'attachment') {
            $pdf = Pdf::extract($post, $old);
            $pdf['fields'] = trim($row['fields'].' '.$pdf['fields']);
            $row = array_replace($row, $pdf);
            $row['url'] = Config::flag('pdf_parent') && $post->post_parent ? get_permalink($post->post_parent) : wp_get_attachment_url($post->ID);
        }

        // Stem each column and join them into the combined search column
        $all = [];
        foreach (['title', 'content', 'fields', 'terms', 'pdf'] as $column) {
            $row[$column.'_stem'] = Text::index($row[$column]);
            $all[] = $row[$column.'_stem'];
        }

        // Keep the encoded short tokens in their own column
        $row['search_stem'] = implode(' uamsboundaryzz ', $all);
        $row['short_tokens'] = implode(' ', array_filter(explode(' ', $row['search_stem']), static fn (string $w): bool => str_starts_with($w, 'uamsshort')));

        return $row;
    }

    /**
     * Collect the allowed field values saved inside blocks, including nested
     * blocks.
     *
     * @param  array<mixed>  $blocks  Parsed blocks.
     * @param  array<mixed>  $allowed  Configured field names and weights.
     * @param  array<string, FieldRow>  $fields  Field rows, added to
     *                                           in place under `block:<name>` keys.
     * @param  int  $depth  Nesting level, capped at 20.
     */
    private static function blocks(
        array $blocks,
        array $allowed,
        array &$fields,
        int $depth = 0
    ): void {
        // Stop at the nesting limit
        if ($depth > 20) {
            return;
        }

        // Check each block
        foreach ($blocks as $block) {
            // Parsed blocks are arrays, and a block with no attributes or no inner blocks reads as empty, so these casts change no result.
            // @pest-mutate-ignore:RemoveArrayCast
            $block = (array) $block;
            // owner: @joshdaugherty, review: 2027-01-24
            // @pest-mutate-ignore:RemoveArrayCast
            $attributes = (array) ($block['attrs'] ?? []);
            // A block's saved ACF fields are an array too.
            // owner: @joshdaugherty, review: 2027-01-24
            // @pest-mutate-ignore:RemoveArrayCast
            $data = (array) ($attributes['data'] ?? []);
            foreach ($allowed as $name => $weight) {
                $values = [];
                foreach ($data as $key => $value) {
                    // ACF's saved repeater keys are field_0_child; never include _field key references.
                    if ($key === $name || str_starts_with(Cast::string($key), $name.'_')) {
                        // The block saves each field's key beside its value under `_<name>`. A key that does not start with `field_` reads the same as an empty one, so the default changes no result.
                        // owner: @joshdaugherty, review: 2027-01-24
                        // @pest-mutate-ignore:EmptyStringToNotEmpty
                        $field_key = $data['_'.$key] ?? '';
                        // The same holds for a key that is not text.
                        // owner: @joshdaugherty, review: 2027-01-24
                        // @pest-mutate-ignore:EmptyStringToNotEmpty
                        $field_key = \is_string($field_key) ? $field_key : '';
                        $values[] = Text::flatten(FieldText::readable($value, $field_key, Cast::string($key)));
                    }
                }

                if ($values !== []) {
                    $fields['block:'.$name] = [
                        'text' => ($fields['block:'.$name]['text'] ?? '').' '.implode(' ', $values),
                        'weight' => max(0, Cast::float($weight)),
                        'source' => 'fields',
                    ];
                }
            }

            // Check the blocks inside this one
            // @pest-mutate-ignore:RemoveArrayCast
            $inner = (array) ($block['innerBlocks'] ?? []);
            if ($inner !== []) {
                self::blocks($inner, $allowed, $fields, $depth + 1);
            }
        }
    }

    /**
     * Log field values the indexer cannot read.
     *
     * @param  mixed  $value  A field value, possibly nested.
     * @param  int  $id  Post ID.
     * @param  string  $field  Field name.
     * @param  int  $depth  Nesting level, capped at 12.
     */
    private static function log_skips(
        mixed $value,
        int $id,
        string $field,
        int $depth = 0
    ): void {
        // Log a value nested too deeply
        if ($depth > 12) {
            error_log('UAMS Search: skipped deeply nested field site='.get_current_blog_id().' post='.$id.' field='.$field);

            return;
        }

        // Log an object or resource, which cannot be indexed
        if (\is_object($value) || \is_resource($value)) {
            error_log('UAMS Search: skipped unsupported field value site='.get_current_blog_id().' post='.$id.' field='.$field.' type='.get_debug_type($value));
        }

        // Check each item of an array
        if (\is_array($value)) {
            foreach ($value as $item) {
                self::log_skips($item, $id, $field, $depth + 1);
            }
        }
    }
}
