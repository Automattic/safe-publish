# Hooks and Filters

Safe Publish provides WordPress actions and filters at key extension points.

**Actions** allow you to add functionality at specific points. Action callbacks do not return values.

**Filters** allow you to modify data as it passes through the plugin. Filter callbacks must return the modified value.

[Learn more about WordPress Hooks](https://developer.wordpress.org/plugins/hooks/)

## Actions

### `safe_publish_event_logged`

Fires after any event is recorded to the audit log (e.g. import, export, auth, content, media, or dispatch channels).

Authentication failures raised before a request authenticates are recorded once per failure type per five-minute window, bounding audit log growth on a surface whose volume is set by the caller. Only the first occurrence of a type in a window fires this action; later ones are dropped whatever their payload, so a subscriber sees a sample of pre-authentication failures rather than all of them. Their payload strings are stored capped at 256 bytes.

**Parameters:**

- `string $channel` — event channel (e.g. `'import'`, `'export'`, `'auth'`, `'content'`, `'media'`, `'dispatch'`)
- `string $event` — event type identifier (e.g. `'CONTENT_EXPORTED'`, `'SIGNATURE_INVALID'`)
- `array $data` — event payload. Always includes `timestamp` (GMT mysql), `site_url` (local site, from `get_site_url()`), `user_agent`, `request_uri`, `actor_user_id` (int), `actor_display_name` (string snapshot), and `actor_source` (one of `cli`, `cron`, `hmac`, `xmlrpc`, `ajax`, `rest`, `admin`, `front`, `unknown`). Unauthenticated contexts (e.g. webhook callbacks) record `actor_user_id` of `0` and an empty display name; `actor_source` then disambiguates the origin. `user_agent` and `request_uri` are stored capped at 512 bytes. Channel-specific fields are merged in alongside these reserved keys, which cannot be overridden by callers.

**Example:**

```php
add_action( 'safe_publish_event_logged', function( string $channel, string $event, array $data ): void {
    if ( 'export' === $channel && in_array( $event, array( 'EXPORT_REQUEST_ERROR', 'EXPORT_RESPONSE_BAD_STATUS' ), true ) ) {
        error_log( 'Safe Publish export failed: ' . wp_json_encode( $data ) );
    }
}, 10, 3 );
```

## Filters

### `safe_publish_manage_capability`

Filters the capability required for Safe Publish admin screens, AJAX handlers, management operations, abilities, and edits to its tracking custom fields. Default: `manage_safe_publish`. Returning another capability replaces the default management contract, including its compatibility mapping.

For per-post reads, callers lacking the resolved management capability require the post type's `edit_posts` capability, while `edit_post` is always required for the mapped local post. See the [capability contract](api.md#capability-contract).

**Parameters:**

- `string $capability`: management capability

**Returns:** A non-empty `string`. Invalid values fall back to `manage_safe_publish`.

**Example:**

```php
add_filter(
    'safe_publish_manage_capability',
    static fn( string $_capability ): string => 'edit_safe_publish'
);
```

### `safe_publish_request_timeout`

Filter the HTTP request timeout in seconds for REST API requests. Default: `10`.

Note: this filter applies only to REST API calls (e.g. fetching post data and featured image metadata). Image downloads use WordPress core's `download_url()` directly and are not affected by this filter.

**Parameters:**

- `int $timeout`

**Returns:** `int`

**Example:**

```php
add_filter( 'safe_publish_request_timeout', fn( int $timeout ): int => 30 );
```

### `safe_publish_request_args`

Filter HTTP request arguments before any outgoing request to a source site.

`$args` carries a default `limit_response_size` of 10 MB that caps the response body buffered into memory, preventing an oversized response from a source site from exhausting the PHP worker. Image downloads use WordPress core's `download_url()` directly and are not affected.

**Parameters:**

- `array $args` — `wp_remote_get`/`wp_remote_post` arguments
- `string $url` — request URL

**Returns:** `array`

**Example:**

```php
add_filter( 'safe_publish_request_args', function( array $args, string $url ): array {
    $args['headers']['X-Custom-Header'] = 'value';
    return $args;
}, 10, 2 );
```

### `safe_publish_source_fetch_query_args`

Filter the query string of the single-post fetch to the source site. Useful for requesting additional top-level response keys or passing source-specific arguments. Note that `_fields` is subtractive — using it drops the fields the import requires. See [Migrating ACF and Secure Custom Fields Values](acf-scf.md).

**Parameters:**

- `array $query_args` — query args appended to the fetch URL (includes `_embed`, plus `context` when authenticated)
- `array $context` — fetch context: `source_post_id` (int), `post_type` (string), `source_site_url` (string)

**Returns:** `array`

**Example:**

```php
add_filter( 'safe_publish_source_fetch_query_args', function( array $query_args, array $context ): array {
    $query_args['custom_source_arg'] = '1';
    return $query_args;
}, 10, 2 );
```

### `safe_publish_source_post_meta`

Filter the post meta imported from the source, before it is written to the destination. Receives the full decoded REST response, so integrations can merge in values from other top-level keys such as ACF/SCF's `acf` object. See [Migrating ACF and Secure Custom Fields Values](acf-scf.md) and [Migrating Yoast SEO Meta](yoast.md).

**Parameters:**

- `array $meta` — meta from the REST `meta` object (empty array when the response has none)
- `array $data` — the full decoded REST response for the post
- `array $context` — fetch context: `source_post_id` (int), `post_type` (string), `source_site_url` (string)

**Returns:** `array`

**Example:**

```php
add_filter( 'safe_publish_source_post_meta', function( array $meta, array $data ): array {
    // Source values are untrusted; sanitize for the field's type.
    $value = $data['acf']['hero_title'] ?? $meta['hero_title'] ?? '';
    $value = is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';

    // Write the key last, on every import, so it replaces the source's value.
    unset( $meta['hero_title'] );
    $meta['hero_title'] = $value;

    return $meta;
}, 10, 2 );
```

Because the example writes `hero_title` on every import, the field stores empty when the source has no value for it, replacing any value set only on the destination.

### `safe_publish_import_allowed_meta_keys`

Filter which reserved core meta keys an import may write. The import skips two groups of reserved keys: every key that starts with `safe_publish_` or `_safe_publish_`, which no filter re-enables, and core keys that hold destination state or source-side IDs and paths — `_edit_last`, `_edit_lock`, `_encloseme`, `_pingme`, `_thumbnail_id`, `_wp_attached_file`, `_wp_attachment_backup_sizes`, `_wp_attachment_metadata`, `_wp_desired_post_slug`, `_wp_old_date`, `_wp_old_slug`, `_wp_trash_meta_comments_status`, `_wp_trash_meta_status`, and `_wp_trash_meta_time`. Variants the database treats as the same key, such as `_Thumbnail_ID`, are skipped too. Every other key imports unchanged, underscore-prefixed ones included.

Return the core keys to import anyway. Do this only where the destination can use the source's value: `_thumbnail_id` and `_wp_attached_file`, for example, hold source-side IDs and paths. Avoid `_wp_old_slug` and `_wp_old_date`: WordPress writes its own rows for them on the destination, and an import overwrites every row. Allowing a key also allows its variants.

A skipped key does not fail the import. If it carries a value, a `reserved_meta_skipped` warning names it in the import results and on the item's history row. An empty value, which REST sends for a registered key the post stores nothing for, is skipped without a warning. To skip more keys, or to skip a reserved key without a warning, unset them in `safe_publish_source_post_meta`.

**Parameters:**

- `string[] $allowed_keys` — reserved core keys the import may write (default empty array)
- `string[] $reserved_keys` — every reserved core key

**Returns:** `string[]`

**Example:**

```php
// Both sites share user IDs, so keep the source's last editor; skip the rest.
add_filter(
    'safe_publish_import_allowed_meta_keys',
    static fn( array $allowed ): array => array_merge( $allowed, array( '_edit_last' ) )
);
```

To import every reserved core key, as imports did before the policy existed:

```php
add_filter(
    'safe_publish_import_allowed_meta_keys',
    static fn( array $_allowed, array $reserved ): array => $reserved,
    10,
    2
);
```

### `safe_publish_import_allow_author_fallback`

Filter whether the import may fall back to the importing author when the source author cannot be matched on the destination site. By default, an unmatched source author aborts the import.

When this filter returns `true`:

- **New post + no author match** — `post_author` is set to the importing user (`get_current_user_id()`).
- **Update + no author match** — the destination post's existing `post_author` is preserved unchanged.
- Either case records a warning on the import items row and surfaces it in the import results UI.

Imports still abort when the source post has no resolvable author (e.g., the author was deleted on the source).

Enabling the fallback relaxes the source-canonical guarantee.

**Parameters:**

- `bool $enabled` — whether the fallback is enabled (default `false`)

**Returns:** `bool`

**Example:**

```php
// Allow the importing user to take over when the source author is unmatched.
add_filter( 'safe_publish_import_allow_author_fallback', '__return_true' );
```

### `safe_publish_import_allow_orphans`

Filter whether a hierarchical post may be imported as orphan when its source parent cannot be resolved on the destination site. By default, an unresolved parent aborts the import.

When this filter returns `true`:

- The post is imported with `post_parent = 0`.
- A `parent_orphaned` warning is recorded on the import items row and surfaced in the import results UI. The warning carries a `reason` of either `not_imported` (parent never imported and not in the current bulk batch) or `failed_in_batch` (parent was in the batch but did not succeed).

Enabling the fallback relaxes the source-canonical guarantee for parent relationships. Review the import results UI or **Manage → Needs attention** for warnings whenever it's enabled.

**Parameters:**

- `bool $enabled` — whether the fallback is enabled (default `false`)

**Returns:** `bool`

**Example:**

```php
// Allow hierarchical posts to be imported as orphans when their parent is unresolved.
add_filter( 'safe_publish_import_allow_orphans', '__return_true' );
```

### `safe_publish_dev_ssl_verify`

Filter SSL certificate verification. Primarily useful in local development environments with self-signed certificates.

The filter runs only when `wp_get_environment_type()` is `local` or `development`, and only for loopback hosts and the reserved `.test`, `.local`, and `.localhost` TLDs. Other requests verify certificates regardless of this filter. **Test Connection** and media file downloads always verify certificates.

**Parameters:**

- `bool $verify` — current verification state
- `string $url` — request URL

**Returns:** `bool`

**Example:**

```php
// Force SSL verification even on .local domains.
add_filter( 'safe_publish_dev_ssl_verify', '__return_true' );
```

### `safe_publish_auth_max_time_diff`

Filter the maximum allowed time difference (in seconds) between a request's timestamp and the server time when validating HMAC signatures. Default: `300`.

**Parameters:**

- `int $max_diff`

**Returns:** `int`

**Example:**

```php
add_filter( 'safe_publish_auth_max_time_diff', fn( int $diff ): int => 600 );
```

## Best Practices

1. Always return values in filters.
2. Check that array keys exist before accessing them.
3. Handle errors gracefully — log but do not re-throw.
4. Test thoroughly when modifying core plugin logic.

## Next Steps

- [Custom Post Types](post-types.md) - Adding post type support
- [REST API Extension](api.md) - Extending the API
- [Extending Guide](index.md) - Back to extending overview
