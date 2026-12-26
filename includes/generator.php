<?php
/**
 * Tools › Easy Content Lists: a shortcode generator with a live preview, and the Razorfrog sidebar.
 *
 * @package Easy_Content_Lists
 */

defined( 'ABSPATH' ) || exit;

/**
 * The generator page's slug and hook suffix.
 */
const RFLISTS_PAGE_SLUG = 'easy-content-lists';

/**
 * Each shortcode's attributes and defaults, as the shortcode functions use them.
 * The preview only passes on attributes listed here.
 *
 * @return array<string, array{shortcode: string, callback: string, atts: string[]}>
 */
function rflists_generator_types() {
	return array(
		'pages'    => array(
			'shortcode' => 'razorfrog_pages_list',
			'callback'  => 'rflists_pages_list_function',
			'atts'      => array( 'orderby', 'order', 'exclude', 'child_of', 'col', 'error_message' ),
		),
		'posts'    => array(
			'shortcode' => 'razorfrog_posts_list',
			'callback'  => 'rflists_posts_list_function',
			'atts'      => array( 'post_type', 'orderby', 'order', 'exclude', 'posts_per_page', 'col', 'taxonomy', 'terms', 'meta_key', 'meta_value', 'error_message' ),
		),
		'taxonomy' => array(
			'shortcode' => 'razorfrog_taxonomy_list',
			'callback'  => 'rflists_taxonomy_list_function',
			'atts'      => array( 'taxonomy', 'orderby', 'order', 'col', 'count', 'error_message' ),
		),
		'tags'     => array(
			'shortcode' => 'razorfrog_tags_list',
			'callback'  => 'rflists_tags_list_function',
			'atts'      => array( 'query_type', 'tags_ids', 'max_count', 'size_from', 'size_to', 'error_message' ),
		),
	);
}

/**
 * Adds the page under Tools.
 */
function rflists_generator_menu() {
	add_management_page(
		__( 'Easy Content Lists', 'easy-content-lists' ),
		__( 'Easy Content Lists', 'easy-content-lists' ),
		'edit_posts',
		RFLISTS_PAGE_SLUG,
		'rflists_generator_page'
	);
}
add_action( 'admin_menu', 'rflists_generator_menu' );

/**
 * Adds a "Shortcode generator" link to the plugin's row on the Plugins screen.
 *
 * @param string[] $links Existing action links.
 * @return string[]
 */
function rflists_generator_action_link( $links ) {
	array_unshift(
		$links,
		sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'tools.php?page=' . RFLISTS_PAGE_SLUG ) ),
			esc_html__( 'Shortcode generator', 'easy-content-lists' )
		)
	);
	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( RFLISTS_FILE ), 'rflists_generator_action_link' );

/**
 * Taxonomies people can pick, with their terms, for the posts and taxonomy lists.
 *
 * @return array<string, array{label: string, types: string[], terms: array<int, array{slug: string, name: string}>}>
 */
function rflists_generator_taxonomies() {
	$out = array();
	foreach ( get_taxonomies( array( 'public' => true, 'show_ui' => true ), 'objects' ) as $tax ) {
		if ( 'post_format' === $tax->name ) {
			continue;
		}
		$terms = get_terms(
			array(
				'taxonomy'   => $tax->name,
				'hide_empty' => false,
				'number'     => 500,
				'orderby'    => 'name',
			)
		);
		$list  = array();
		if ( ! is_wp_error( $terms ) ) {
			foreach ( $terms as $term ) {
				$list[] = array(
					'slug' => $term->slug,
					'name' => $term->name,
				);
			}
		}
		$out[ $tax->name ] = array(
			'label' => $tax->labels->singular_name,
			'types' => array_values( (array) $tax->object_type ),
			'terms' => $list,
		);
	}
	return $out;
}

/**
 * Loads the page's styles and script.
 *
 * @param string $hook_suffix The current admin page.
 */
function rflists_generator_assets( $hook_suffix ) {
	if ( 'tools_page_' . RFLISTS_PAGE_SLUG !== $hook_suffix ) {
		return;
	}
	$base = plugin_dir_url( RFLISTS_FILE );

	// The front-end stylesheet, so the preview looks like the list on the site.
	wp_enqueue_style( 'razorfrog-plugin-styles', $base . 'style.css', array(), RFLISTS_VERSION );
	wp_enqueue_style( 'easy-content-lists-admin', $base . 'assets/admin.css', array(), RFLISTS_VERSION );
	wp_enqueue_script( 'easy-content-lists-generator', $base . 'assets/generator.js', array(), RFLISTS_VERSION, true );
	wp_add_inline_script(
		'easy-content-lists-generator',
		'window.rflistsGenerator = ' . wp_json_encode(
			array(
				'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( 'rflists_preview' ),
				'shortcodes' => wp_list_pluck( rflists_generator_types(), 'shortcode' ),
				'taxonomies' => rflists_generator_taxonomies(),
				'i18n'       => array(
					'copied'      => __( 'Shortcode copied.', 'easy-content-lists' ),
					'copyFailed'  => __( 'Copy didn\'t work. Select the shortcode and copy it yourself.', 'easy-content-lists' ),
					'noTerms'     => __( 'This taxonomy has no terms yet.', 'easy-content-lists' ),
					'pickTerms'   => __( 'Choose at least one term, or the list shows every post.', 'easy-content-lists' ),
					'previewFail' => __( 'The preview couldn\'t load. The shortcode still works.', 'easy-content-lists' ),
					'empty'       => __( 'This list is empty right now. Visitors will see nothing, or your custom message.', 'easy-content-lists' ),
				),
			)
		) . ';',
		'before'
	);
}
add_action( 'admin_enqueue_scripts', 'rflists_generator_assets' );

/**
 * Renders the preview of a list (AJAX).
 */
function rflists_generator_preview() {
	check_ajax_referer( 'rflists_preview', 'nonce' );
	if ( ! current_user_can( 'edit_posts' ) ) {
		wp_send_json_error( null, 403 );
	}

	$types = rflists_generator_types();
	$type  = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : '';
	if ( ! isset( $types[ $type ] ) || ! function_exists( $types[ $type ]['callback'] ) ) {
		wp_send_json_error( null, 400 );
	}

	$raw  = isset( $_POST['atts'] ) && is_array( $_POST['atts'] ) ? wp_unslash( $_POST['atts'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each value is sanitized below.
	$atts = array();
	foreach ( $types[ $type ]['atts'] as $name ) {
		if ( isset( $raw[ $name ] ) && is_scalar( $raw[ $name ] ) ) {
			$atts[ $name ] = sanitize_text_field( (string) $raw[ $name ] );
		}
	}

	$html = call_user_func( $types[ $type ]['callback'], $atts );
	wp_send_json_success( array( 'html' => $html ) );
}
add_action( 'wp_ajax_rflists_preview', 'rflists_generator_preview' );

/**
 * Prints a <select>.
 *
 * @param string               $id      Element id.
 * @param string               $attr    Shortcode attribute.
 * @param string               $default The shortcode's default value.
 * @param array<string,string> $options Value => label.
 * @param string               $extra   Extra attributes, already escaped.
 */
function rflists_generator_select( $id, $attr, $default, $options, $extra = '' ) {
	printf( '<select id="%s" data-attr="%s" data-default="%s"%s>', esc_attr( $id ), esc_attr( $attr ), esc_attr( $default ), $extra ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $extra is built from escaped parts by the caller.
	foreach ( $options as $value => $label ) {
		printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( (string) $value, $default, false ), esc_html( $label ) );
	}
	echo '</select>';
}

/**
 * Prints a labeled field row.
 *
 * @param string   $id    The control's id.
 * @param string   $label Label text.
 * @param callable $field Prints the control.
 * @param string   $hint  Optional hint under the control.
 */
function rflists_generator_row( $id, $label, $field, $hint = '' ) {
	echo '<div class="ecl-row">';
	printf( '<label for="%s">%s</label>', esc_attr( $id ), esc_html( $label ) );
	echo '<div class="ecl-control">';
	call_user_func( $field );
	if ( $hint ) {
		printf( '<p class="description" id="%s-hint">%s</p>', esc_attr( $id ), esc_html( $hint ) );
	}
	echo '</div></div>';
}

/**
 * Prints the "when the list is empty" choice shared by all four lists.
 *
 * @param string $type    List type.
 * @param string $default The shortcode's built-in message.
 */
function rflists_generator_message_field( $type, $default ) {
	$name = 'ecl-' . $type . '-message';
	?>
	<fieldset class="ecl-row ecl-message" data-attr="error_message" data-kind="message" data-default="<?php echo esc_attr( $default ); ?>">
		<legend><?php esc_html_e( 'When the list is empty', 'easy-content-lists' ); ?></legend>
		<div class="ecl-control">
			<label><input type="radio" name="<?php echo esc_attr( $name ); ?>" value="default" checked> <?php esc_html_e( 'Show nothing to visitors (editors see a short error)', 'easy-content-lists' ); ?></label>
			<label><input type="radio" name="<?php echo esc_attr( $name ); ?>" value="none"> <?php esc_html_e( 'Show nothing to anyone', 'easy-content-lists' ); ?></label>
			<label><input type="radio" name="<?php echo esc_attr( $name ); ?>" value="custom"> <?php esc_html_e( 'Show this message to everyone:', 'easy-content-lists' ); ?></label>
			<input type="text" class="regular-text ecl-message-text" aria-label="<?php esc_attr_e( 'Message to show when the list is empty', 'easy-content-lists' ); ?>" placeholder="<?php esc_attr_e( 'Nothing here yet.', 'easy-content-lists' ); ?>">
		</div>
	</fieldset>
	<?php
}

/**
 * Column choices, shared by the pages, posts and taxonomy lists.
 *
 * @return array<string,string>
 */
function rflists_generator_columns() {
	return array(
		'1' => __( '1 column', 'easy-content-lists' ),
		'2' => __( '2 columns', 'easy-content-lists' ),
		'3' => __( '3 columns', 'easy-content-lists' ),
		'4' => __( '4 columns', 'easy-content-lists' ),
	);
}

/**
 * Sort direction choices.
 *
 * @return array<string,string>
 */
function rflists_generator_orders() {
	return array(
		'ASC'  => __( 'Ascending (A to Z, oldest first)', 'easy-content-lists' ),
		'DESC' => __( 'Descending (Z to A, newest first)', 'easy-content-lists' ),
	);
}

/**
 * The generator page.
 */
function rflists_generator_page() {
	if ( ! current_user_can( 'edit_posts' ) ) {
		wp_die( esc_html__( 'You do not have permission to access this page.', 'easy-content-lists' ) );
	}

	$icon       = plugins_url( 'assets/razorfrog-icon.png', RFLISTS_FILE );
	$post_types = array();
	// Only types whose posts have their own pages (plus Pages), so every link in a list goes somewhere.
	// wpb_gutenberg_param is WPBakery's internal type.
	foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $pt ) {
		if ( in_array( $pt->name, array( 'attachment', 'wpb_gutenberg_param' ), true ) ) {
			continue;
		}
		if ( $pt->publicly_queryable || 'page' === $pt->name ) {
			$post_types[ $pt->name ] = $pt->labels->name;
		}
	}
	$taxonomies = array();
	foreach ( rflists_generator_taxonomies() as $tax_name => $tax ) {
		$taxonomies[ $tax_name ] = $tax['label'];
	}
	$pages = get_pages(
		array(
			'sort_column' => 'menu_order,post_title',
			'number'      => 500,
		)
	);
	$tags  = get_tags(
		array(
			'hide_empty' => true,
			'number'     => 500,
		)
	);
	?>
	<div class="wrap ecl-wrap">
		<div class="ecl-header">
			<img src="<?php echo esc_url( $icon ); ?>" alt="" width="48" height="48" />
			<div>
				<h1><?php esc_html_e( 'Easy Content Lists', 'easy-content-lists' ); ?></h1>
				<p>
					<?php
					printf(
						/* translators: %s: Razorfrog, linked to its website. */
						esc_html__( 'by %s', 'easy-content-lists' ),
						'<a href="https://razorfrog.com/" target="_blank" rel="noopener noreferrer">Razorfrog</a>'
					);
					?>
					&middot; <?php echo esc_html( sprintf( /* translators: %s: plugin version. */ __( 'Version %s', 'easy-content-lists' ), RFLISTS_VERSION ) ); ?>
				</p>
			</div>
		</div>

		<div class="ecl-layout">
			<div class="ecl-main">
				<p class="ecl-intro"><?php esc_html_e( 'Choose a list and its options. Copy the shortcode into any page, post or widget: it works in the block editor, WPBakery, Elementor and the classic editor.', 'easy-content-lists' ); ?></p>

				<form id="ecl-generator" class="ecl-box" onsubmit="return false;">
					<fieldset class="ecl-types">
						<legend><?php esc_html_e( 'What to list', 'easy-content-lists' ); ?></legend>
						<label><input type="radio" name="ecl-type" value="pages" checked> <?php esc_html_e( 'Pages', 'easy-content-lists' ); ?></label>
						<label><input type="radio" name="ecl-type" value="posts"> <?php esc_html_e( 'Posts', 'easy-content-lists' ); ?></label>
						<label><input type="radio" name="ecl-type" value="taxonomy"> <?php esc_html_e( 'Categories or other terms', 'easy-content-lists' ); ?></label>
						<label><input type="radio" name="ecl-type" value="tags"> <?php esc_html_e( 'Tag cloud', 'easy-content-lists' ); ?></label>
					</fieldset>

					<?php /* Pages. */ ?>
					<div class="ecl-section" data-type="pages">
						<?php
						rflists_generator_row(
							'ecl-pages-child_of',
							__( 'Pages under', 'easy-content-lists' ),
							function () {
								$dropdown = wp_dropdown_pages(
									array(
										'echo'              => 0,
										'id'                => 'ecl-pages-child_of',
										'name'              => 'ecl-pages-child_of',
										'show_option_none'  => esc_html__( 'All pages', 'easy-content-lists' ),
										'option_none_value' => '0',
										'sort_column'       => 'menu_order,post_title',
									)
								);
								if ( $dropdown ) {
									echo str_replace( '<select ', '<select data-attr="child_of" data-default="0" ', $dropdown ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_dropdown_pages() escapes its output.
								} else {
									echo '<select id="ecl-pages-child_of" data-attr="child_of" data-default="0"><option value="0">' . esc_html__( 'All pages', 'easy-content-lists' ) . '</option></select>';
								}
							},
							__( 'Choose a page to list only the pages under it.', 'easy-content-lists' )
						);
						rflists_generator_row(
							'ecl-pages-orderby',
							__( 'Sort by', 'easy-content-lists' ),
							function () {
								rflists_generator_select(
									'ecl-pages-orderby',
									'orderby',
									'title',
									array(
										'title'      => __( 'Title', 'easy-content-lists' ),
										'menu_order' => __( 'Page order (set in Page Attributes)', 'easy-content-lists' ),
										'date'       => __( 'Date published', 'easy-content-lists' ),
										'modified'   => __( 'Date last updated', 'easy-content-lists' ),
									)
								);
							},
							__( 'Child pages stay under their parent page.', 'easy-content-lists' )
						);
						rflists_generator_row(
							'ecl-pages-order',
							__( 'Order', 'easy-content-lists' ),
							function () {
								rflists_generator_select( 'ecl-pages-order', 'order', 'ASC', rflists_generator_orders() );
							}
						);
						rflists_generator_row(
							'ecl-pages-col',
							__( 'Columns', 'easy-content-lists' ),
							function () {
								rflists_generator_select( 'ecl-pages-col', 'col', '1', rflists_generator_columns() );
							},
							__( 'On wide screens. Phones always show one column.', 'easy-content-lists' )
						);
						?>
						<fieldset class="ecl-row" data-attr="exclude" data-kind="group" data-default="">
							<legend><?php esc_html_e( 'Leave out', 'easy-content-lists' ); ?></legend>
							<div class="ecl-control">
								<div class="ecl-checklist">
									<?php
									foreach ( (array) $pages as $page ) {
										$depth = count( get_post_ancestors( $page ) );
										printf(
											'<label style="padding-left:%sem"><input type="checkbox" value="%d"> %s</label>',
											esc_attr( (string) ( $depth * 1.25 ) ),
											(int) $page->ID,
											esc_html( '' !== $page->post_title ? $page->post_title : __( '(no title)', 'easy-content-lists' ) )
										);
									}
									?>
								</div>
								<p class="description"><?php esc_html_e( 'Password-protected and private pages are always left out.', 'easy-content-lists' ); ?></p>
							</div>
						</fieldset>
						<?php rflists_generator_message_field( 'pages', 'ERROR: Can\'t find pages.' ); ?>
					</div>

					<?php /* Posts. */ ?>
					<div class="ecl-section" data-type="posts" hidden>
						<?php
						rflists_generator_row(
							'ecl-posts-post_type',
							__( 'Post type', 'easy-content-lists' ),
							function () use ( $post_types ) {
								rflists_generator_select( 'ecl-posts-post_type', 'post_type', 'post', $post_types );
							}
						);
						rflists_generator_row(
							'ecl-posts-taxonomy',
							__( 'Only posts in', 'easy-content-lists' ),
							function () {
								echo '<select id="ecl-posts-taxonomy" data-attr="taxonomy" data-default="" data-kind="taxonomy"><option value="">' . esc_html__( 'Any category or term', 'easy-content-lists' ) . '</option></select>';
							}
						);
						?>
						<fieldset class="ecl-row" data-attr="terms" data-kind="group" data-default="" data-terms hidden>
							<legend><?php esc_html_e( 'Terms', 'easy-content-lists' ); ?></legend>
							<div class="ecl-control">
								<div class="ecl-checklist"></div>
								<p class="description ecl-terms-hint"></p>
							</div>
						</fieldset>
						<?php
						rflists_generator_row(
							'ecl-posts-orderby',
							__( 'Sort by', 'easy-content-lists' ),
							function () {
								rflists_generator_select(
									'ecl-posts-orderby',
									'orderby',
									'date',
									array(
										'date'           => __( 'Date published', 'easy-content-lists' ),
										'title'          => __( 'Title', 'easy-content-lists' ),
										'modified'       => __( 'Date last updated', 'easy-content-lists' ),
										'menu_order'     => __( 'Menu order', 'easy-content-lists' ),
										'comment_count'  => __( 'Number of comments', 'easy-content-lists' ),
										'rand'           => __( 'Random', 'easy-content-lists' ),
										'meta_value'     => __( 'Custom field value (set the field below)', 'easy-content-lists' ),
										'meta_value_num' => __( 'Custom field number (set the field below)', 'easy-content-lists' ),
									)
								);
							}
						);
						rflists_generator_row(
							'ecl-posts-order',
							__( 'Order', 'easy-content-lists' ),
							function () {
								rflists_generator_select( 'ecl-posts-order', 'order', 'DESC', rflists_generator_orders() );
							}
						);
						rflists_generator_row(
							'ecl-posts-posts_per_page',
							__( 'How many', 'easy-content-lists' ),
							function () {
								echo '<input type="number" id="ecl-posts-posts_per_page" class="small-text" min="-1" step="1" value="100" data-attr="posts_per_page" data-default="100" aria-describedby="ecl-posts-posts_per_page-hint">';
							},
							__( 'Enter -1 to show every post.', 'easy-content-lists' )
						);
						rflists_generator_row(
							'ecl-posts-col',
							__( 'Columns', 'easy-content-lists' ),
							function () {
								rflists_generator_select( 'ecl-posts-col', 'col', '1', rflists_generator_columns() );
							},
							__( 'On wide screens. Phones always show one column.', 'easy-content-lists' )
						);
						rflists_generator_row(
							'ecl-posts-exclude',
							__( 'Leave out post IDs', 'easy-content-lists' ),
							function () {
								echo '<input type="text" id="ecl-posts-exclude" class="regular-text" inputmode="numeric" placeholder="12, 34" data-attr="exclude" data-default="" data-kind="ids" aria-describedby="ecl-posts-exclude-hint">';
							},
							__( 'Separate IDs with commas. A post\'s ID is in its edit link (post=123).', 'easy-content-lists' )
						);
						?>
						<details class="ecl-advanced">
							<summary><?php esc_html_e( 'Custom field filter', 'easy-content-lists' ); ?></summary>
							<?php
							rflists_generator_row(
								'ecl-posts-meta_key',
								__( 'Field name', 'easy-content-lists' ),
								function () {
									echo '<input type="text" id="ecl-posts-meta_key" class="regular-text" data-attr="meta_key" data-default="" aria-describedby="ecl-posts-meta_key-hint">';
								},
								__( 'Needed to sort by a custom field. With a value below, only posts where the field equals it are listed.', 'easy-content-lists' )
							);
							rflists_generator_row(
								'ecl-posts-meta_value',
								__( 'Field value', 'easy-content-lists' ),
								function () {
									echo '<input type="text" id="ecl-posts-meta_value" class="regular-text" data-attr="meta_value" data-default="">';
								}
							);
							?>
						</details>
						<?php rflists_generator_message_field( 'posts', 'ERROR: Can\'t find posts.' ); ?>
					</div>

					<?php /* Taxonomy terms. */ ?>
					<div class="ecl-section" data-type="taxonomy" hidden>
						<?php
						rflists_generator_row(
							'ecl-taxonomy-taxonomy',
							__( 'Taxonomy', 'easy-content-lists' ),
							function () use ( $taxonomies ) {
								rflists_generator_select( 'ecl-taxonomy-taxonomy', 'taxonomy', 'category', $taxonomies );
							},
							__( 'Terms with no posts are left out.', 'easy-content-lists' )
						);
						rflists_generator_row(
							'ecl-taxonomy-orderby',
							__( 'Sort by', 'easy-content-lists' ),
							function () {
								rflists_generator_select(
									'ecl-taxonomy-orderby',
									'orderby',
									'title',
									array(
										'title' => __( 'Name', 'easy-content-lists' ),
										'count' => __( 'Number of posts', 'easy-content-lists' ),
										'slug'  => __( 'Slug', 'easy-content-lists' ),
									)
								);
							},
							__( 'Child terms stay under their parent.', 'easy-content-lists' )
						);
						rflists_generator_row(
							'ecl-taxonomy-order',
							__( 'Order', 'easy-content-lists' ),
							function () {
								rflists_generator_select( 'ecl-taxonomy-order', 'order', 'ASC', rflists_generator_orders() );
							}
						);
						rflists_generator_row(
							'ecl-taxonomy-col',
							__( 'Columns', 'easy-content-lists' ),
							function () {
								rflists_generator_select( 'ecl-taxonomy-col', 'col', '1', rflists_generator_columns() );
							},
							__( 'On wide screens. Phones always show one column.', 'easy-content-lists' )
						);
						?>
						<div class="ecl-row">
							<span class="ecl-label-spacer" aria-hidden="true"></span>
							<div class="ecl-control">
								<label><input type="checkbox" id="ecl-taxonomy-count" data-attr="count" data-default="true" data-kind="bool" checked> <?php esc_html_e( 'Show how many posts each term has', 'easy-content-lists' ); ?></label>
							</div>
						</div>
						<?php rflists_generator_message_field( 'taxonomy', 'ERROR: Can\'t find taxonomy.' ); ?>
					</div>

					<?php /* Tag cloud. */ ?>
					<div class="ecl-section" data-type="tags" hidden>
						<?php
						rflists_generator_row(
							'ecl-tags-query_type',
							__( 'Tags to show', 'easy-content-lists' ),
							function () {
								rflists_generator_select(
									'ecl-tags-query_type',
									'query_type',
									'exclude',
									array(
										'exclude' => __( 'All tags except the ones checked below', 'easy-content-lists' ),
										'include' => __( 'Only the tags checked below', 'easy-content-lists' ),
									)
								);
							}
						);
						?>
						<fieldset class="ecl-row" data-attr="tags_ids" data-kind="group" data-default="">
							<legend><?php esc_html_e( 'Tags', 'easy-content-lists' ); ?></legend>
							<div class="ecl-control">
								<div class="ecl-checklist">
									<?php
									if ( empty( $tags ) || is_wp_error( $tags ) ) {
										echo '<p>' . esc_html__( 'No tags are in use yet.', 'easy-content-lists' ) . '</p>';
									} else {
										foreach ( $tags as $tag ) {
											printf( '<label><input type="checkbox" value="%d"> %s <span class="ecl-count">(%d)</span></label>', (int) $tag->term_id, esc_html( $tag->name ), (int) $tag->count );
										}
									}
									?>
								</div>
							</div>
						</fieldset>
						<?php
						rflists_generator_row(
							'ecl-tags-max_count',
							__( 'Most tags to show', 'easy-content-lists' ),
							function () {
								echo '<input type="number" id="ecl-tags-max_count" class="small-text" min="1" step="1" value="100" data-attr="max_count" data-default="100" aria-describedby="ecl-tags-max_count-hint">';
							},
							__( 'The most-used tags are kept.', 'easy-content-lists' )
						);
						rflists_generator_row(
							'ecl-tags-size_from',
							__( 'Smallest text size (px)', 'easy-content-lists' ),
							function () {
								echo '<input type="number" id="ecl-tags-size_from" class="small-text" min="1" step="1" value="16" data-attr="size_from" data-default="16">';
							}
						);
						rflists_generator_row(
							'ecl-tags-size_to',
							__( 'Largest text size (px)', 'easy-content-lists' ),
							function () {
								echo '<input type="number" id="ecl-tags-size_to" class="small-text" min="1" step="1" value="36" data-attr="size_to" data-default="36">';
							}
						);
						rflists_generator_message_field( 'tags', 'ERROR: Can\'t find tags.' );
						?>
					</div>
				</form>

				<div class="ecl-box ecl-output">
					<label for="ecl-shortcode" class="ecl-output-label"><?php esc_html_e( 'Your shortcode', 'easy-content-lists' ); ?></label>
					<div class="ecl-output-row">
						<textarea id="ecl-shortcode" class="large-text code" rows="2" readonly>[razorfrog_pages_list]</textarea>
						<button type="button" class="button button-primary" id="ecl-copy"><?php esc_html_e( 'Copy', 'easy-content-lists' ); ?></button>
					</div>
					<p id="ecl-copy-status" class="ecl-status" role="status" aria-live="polite"></p>
				</div>

				<div class="ecl-box ecl-preview-box">
					<h2><?php esc_html_e( 'Preview', 'easy-content-lists' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Your theme\'s fonts and colors will apply on the site.', 'easy-content-lists' ); ?></p>
					<div id="ecl-preview" class="ecl-preview"></div>
				</div>
			</div>
			<?php rflists_generator_sidebar(); ?>
		</div>
	</div>
	<?php
}

/**
 * The Razorfrog sidebar: who makes the plugin, where to get help, and our other plugins.
 */
function rflists_generator_sidebar() {
	$wporg   = 'https://wordpress.org/plugins/';
	$icon    = plugins_url( 'assets/razorfrog-icon.png', RFLISTS_FILE );
	$plugins = array(
		'cinza-grid'                  => array( 'Cinza Grid', __( 'A minimal grid plugin built with Isotope.', 'easy-content-lists' ) ),
		'cinza-slider'                => array( 'Cinza Slider', __( 'A minimal slider plugin built with Flickity.', 'easy-content-lists' ) ),
		'woo-product-dropdown-widget' => array( 'Product Dropdown Widget for WooCommerce', __( 'A dropdown of WooCommerce products, by category, sorted by price, reviews or more.', 'easy-content-lists' ) ),
		'bulk-convert-post-format'    => array( 'Bulk Convert Post Format', __( 'Change the post format of every post in a category at once.', 'easy-content-lists' ) ),
		'spinitron-player'            => array( 'Spinitron Player', __( 'A streaming player for radio stations that use Spinitron.', 'easy-content-lists' ) ),
		'link-in-bio-report'          => array( 'Link in Bio Report', __( 'Counts taps on your Instagram links page and emails a weekly report.', 'easy-content-lists' ) ),
		'accessible-restaurant-menus' => array( 'Accessible Restaurant Menus', __( 'Restaurant menus your staff can keep up to date, printed as accessible HTML.', 'easy-content-lists' ) ),
	);
	?>
	<div class="ecl-sidebar">
		<div class="ecl-box ecl-about">
			<a href="https://razorfrog.com/" target="_blank" rel="noopener noreferrer" class="ecl-logo">
				<img src="<?php echo esc_url( $icon ); ?>" alt="" width="40" height="40" />
				<span>Razorfrog</span>
			</a>
			<p><?php esc_html_e( 'Easy Content Lists is a free plugin by Razorfrog, a web agency in San Francisco.', 'easy-content-lists' ); ?></p>
			<p class="ecl-buttons">
				<a class="button" href="https://wordpress.org/support/plugin/easy-content-lists/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Get help', 'easy-content-lists' ); ?></a>
				<a class="button" href="https://wordpress.org/support/plugin/easy-content-lists/reviews/#new-post" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Leave a review', 'easy-content-lists' ); ?></a>
			</p>
		</div>
		<div class="ecl-box">
			<h2><?php esc_html_e( 'More free plugins from Razorfrog', 'easy-content-lists' ); ?></h2>
			<ul class="ecl-plugins">
				<?php foreach ( $plugins as $plugin_slug => $plugin ) : ?>
					<li>
						<a href="<?php echo esc_url( $wporg . $plugin_slug . '/' ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $plugin[0] ); ?></a>
						<span><?php echo esc_html( $plugin[1] ); ?></span>
					</li>
				<?php endforeach; ?>
			</ul>
		</div>
	</div>
	<?php
}
