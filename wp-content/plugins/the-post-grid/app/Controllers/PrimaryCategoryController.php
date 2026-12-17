<?php
/**
 * Primary Category Controller class.
 *
 * Lets editors mark one of a post's assigned categories as "primary".
 * Stored in post meta `_rttpg_primary_category` (term ID). Posts without
 * the meta keep their old behaviour (see Fns::get_primary_term()).
 *
 * @package RT_TPG
 */

namespace RT\ThePostGrid\Controllers;

use RT\ThePostGrid\Helpers\Fns;

// Do not allow directly accessing this file.
if ( ! defined( 'ABSPATH' ) ) {
	exit( 'This script cannot be accessed directly.' );
}

/**
 * Primary Category Controller class.
 */
class PrimaryCategoryController {

	/**
	 * Taxonomy handled by the primary picker.
	 */
	const TAXONOMY = 'category';

	/**
	 * Nonce action / field for the classic editor meta box.
	 */
	const NONCE_ACTION = 'rttpg_primary_category_save';
	const NONCE_FIELD  = 'rttpg_primary_category_nonce';

	/**
	 * Class constructor
	 */
	public function __construct() {
		// Meta must be registered on every request (REST saves are not is_admin()).
		add_action( 'init', [ $this, 'register_meta' ], 99 );

		// Drop a primary that is no longer assigned to the post (any editor, quick edit, REST, CLI).
		add_action( 'set_object_terms', [ $this, 'cleanup_on_terms_change' ], 10, 6 );

		if ( is_admin() ) {
			add_action( 'enqueue_block_editor_assets', [ $this, 'block_editor_assets' ] );
			add_action( 'add_meta_boxes', [ $this, 'add_meta_box' ], 10, 2 );
			add_action( 'save_post', [ $this, 'save_classic' ], 10, 2 );
		}
	}

	/**
	 * Meta key.
	 *
	 * @return string
	 */
	public static function meta_key() {
		return Fns::primary_term_meta_key( self::TAXONOMY );
	}

	/**
	 * Post types that use the category taxonomy and are exposed to REST.
	 *
	 * @return array
	 */
	private function post_types() {
		$taxonomy = get_taxonomy( self::TAXONOMY );

		if ( ! $taxonomy || empty( $taxonomy->object_type ) ) {
			return [];
		}

		return (array) apply_filters( 'rttpg_primary_category_post_types', (array) $taxonomy->object_type );
	}

	/**
	 * Register the post meta for REST / block editor.
	 *
	 * @return void
	 */
	public function register_meta() {
		foreach ( $this->post_types() as $post_type ) {
			register_post_meta(
				$post_type,
				self::meta_key(),
				[
					'type'              => 'integer',
					'single'            => true,
					'default'           => 0,
					'show_in_rest'      => true,
					'sanitize_callback' => 'absint',
					'auth_callback'     => function ( $allowed, $meta_key, $post_id ) {
						return current_user_can( 'edit_post', $post_id );
					},
				]
			);
		}
	}

	/**
	 * Remove the stored primary when it is unassigned from the post.
	 *
	 * @param int    $object_id Post ID.
	 * @param array  $terms     Terms passed in.
	 * @param array  $tt_ids    New term taxonomy IDs.
	 * @param string $taxonomy  Taxonomy.
	 *
	 * @return void
	 */
	public function cleanup_on_terms_change( $object_id, $terms, $tt_ids, $taxonomy ) {
		if ( self::TAXONOMY !== $taxonomy ) {
			return;
		}

		$primary = absint( get_post_meta( $object_id, self::meta_key(), true ) );

		if ( ! $primary ) {
			return;
		}

		if ( ! has_term( $primary, self::TAXONOMY, $object_id ) ) {
			delete_post_meta( $object_id, self::meta_key() );
		}
	}

	/**
	 * Block editor script.
	 *
	 * @return void
	 */
	public function block_editor_assets() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || empty( $screen->post_type ) || ! in_array( $screen->post_type, $this->post_types(), true ) ) {
			return;
		}

		wp_enqueue_script(
			'rttpg-primary-category',
			rtTPG()->get_assets_uri( 'js/primary-category.js' ),
			[ 'wp-hooks', 'wp-element', 'wp-components', 'wp-data', 'wp-core-data', 'wp-i18n' ],
			RT_THE_POST_GRID_VERSION,
			true
		);

		wp_localize_script(
			'rttpg-primary-category',
			'rttpgPrimaryCategory',
			[
				'metaKey'  => self::meta_key(),
				'taxonomy' => self::TAXONOMY,
			]
		);

		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( 'rttpg-primary-category', 'the-post-grid' );
		}
	}

	/**
	 * Classic editor meta box (hidden in the block editor, which uses the JS control).
	 *
	 * @param string   $post_type Post type.
	 * @param \WP_Post $post      Post.
	 *
	 * @return void
	 */
	public function add_meta_box( $post_type, $post = null ) {
		if ( ! in_array( $post_type, $this->post_types(), true ) ) {
			return;
		}

		add_meta_box(
			'rttpg-primary-category',
			esc_html__( 'Primary Category', 'the-post-grid' ),
			[ $this, 'render_meta_box' ],
			$post_type,
			'side',
			'core',
			[ '__back_compat_meta_box' => true ]
		);
	}

	/**
	 * Render the classic meta box.
	 *
	 * @param \WP_Post $post Post.
	 *
	 * @return void
	 */
	public function render_meta_box( $post ) {
		$terms   = get_the_terms( $post->ID, self::TAXONOMY );
		$terms   = ( is_array( $terms ) ) ? $terms : [];
		$primary = absint( get_post_meta( $post->ID, self::meta_key(), true ) );

		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		?>
		<p>
			<label class="screen-reader-text" for="rttpg-primary-category-select"><?php esc_html_e( 'Primary Category', 'the-post-grid' ); ?></label>
			<select name="rttpg_primary_category" id="rttpg-primary-category-select" class="widefat">
				<option value="0"><?php esc_html_e( '— None (show all categories) —', 'the-post-grid' ); ?></option>
				<?php foreach ( $terms as $term ) : ?>
					<option value="<?php echo absint( $term->term_id ); ?>" <?php selected( $primary, $term->term_id ); ?>><?php echo esc_html( $term->name ); ?></option>
				<?php endforeach; ?>
			</select>
		</p>
		<p class="description"><?php esc_html_e( 'Pick from the checked categories. Updates after you tick a category.', 'the-post-grid' ); ?></p>
		<script>
			( function () {
				var box = document.getElementById( 'categorychecklist' );
				var select = document.getElementById( 'rttpg-primary-category-select' );
				if ( ! box || ! select ) {
					return;
				}
				function sync() {
					var current = select.value;
					var checked = box.querySelectorAll( 'input[type="checkbox"]:checked' );
					while ( select.options.length > 1 ) {
						select.remove( 1 );
					}
					Array.prototype.forEach.call( checked, function ( input ) {
						var label = input.parentNode ? input.parentNode.textContent : '';
						select.add( new Option( label.trim(), input.value, false, input.value === current ) );
					} );
					if ( select.value !== current ) {
						select.value = '0';
					}
				}
				box.addEventListener( 'change', sync );
				// Categories added via "Add New Category" arrive checked.
				new MutationObserver( sync ).observe( box, { childList: true, subtree: true } );
			} )();
		</script>
		<?php
	}

	/**
	 * Save from the classic editor.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post.
	 *
	 * @return void
	 */
	public function save_classic( $post_id, $post ) {
		if ( ! isset( $_POST[ self::NONCE_FIELD ], $_POST['rttpg_primary_category'] ) ) {
			return;
		}

		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ), self::NONCE_ACTION ) ) {
			return;
		}

		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) ) {
			return;
		}

		if ( ! in_array( $post->post_type, $this->post_types(), true ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$term_id = absint( wp_unslash( $_POST['rttpg_primary_category'] ) );

		// Only accept a category actually assigned to this post.
		if ( $term_id && has_term( $term_id, self::TAXONOMY, $post_id ) ) {
			update_post_meta( $post_id, self::meta_key(), $term_id );
		} else {
			delete_post_meta( $post_id, self::meta_key() );
		}
	}
}
