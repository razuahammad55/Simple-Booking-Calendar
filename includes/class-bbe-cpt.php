<?php
/**
 * Private Suite post type and its editing fields.
 *
 * @package Bluebird_Booking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Registers the Suite records used by the booking system. */
class BBE_CPT {
	const POST_TYPE = BBE_POST_TYPE;
	const META      = BBE_Properties::META;

	/** @var BBE_Database */
	private $database;
	/** @var BBE_Properties */
	private $properties;
	/** @var array<int,bool> Guard against recursion during a locked removal. */
	private $removing = array();

	/**
	 * Register WordPress hooks.
	 *
	 * @param BBE_Database   $database Shared database access.
	 * @param BBE_Properties $properties Suite configuration.
	 */
	public function __construct( $database, $properties ) {
		$this->database = $database;
		$this->properties = $properties;
		add_action( 'init', array( $this, 'register_post_type' ) );
		add_filter( 'pre_trash_post', array( $this, 'protect_trash' ), 10, 3 );
		add_filter( 'pre_delete_post', array( $this, 'protect_delete' ), 10, 3 );
		add_filter( 'map_meta_cap', array( $this, 'protect_delete_capability' ), 10, 4 );
		add_action( 'add_meta_boxes_' . self::POST_TYPE, array( $this, 'add_meta_boxes' ) );
		add_action( 'save_post_' . self::POST_TYPE, array( $this, 'save_meta' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_editor_assets' ) );
		add_action( 'admin_notices', array( $this, 'editor_notices' ) );
	}

	/**
	 * Register an admin-only post type, with no archive or individual public URL.
	 *
	 * @return void
	 */
	public function register_post_type() {
		// Keep meta capabilities distinct. Mapping a meta capability itself to
		// manage_options would globally remap that primitive in WordPress.
		$capabilities = array(
			'edit_post'   => 'edit_bbe_suite',
			'read_post'   => 'read_bbe_suite',
			'delete_post' => 'delete_bbe_suite',
		);
		foreach ( array( 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'read_private_posts', 'delete_posts', 'delete_private_posts', 'delete_published_posts', 'delete_others_posts', 'edit_private_posts', 'edit_published_posts', 'create_posts' ) as $capability ) {
			$capabilities[ $capability ] = 'manage_options';
		}

		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array(
					'name'          => BBE_SUITE_LABEL_PLURAL,
					'singular_name' => BBE_SUITE_LABEL_SINGULAR,
					'menu_name'     => BBE_SUITE_LABEL_PLURAL,
					/* translators: %s: singular Suite label. */
					'add_new_item'  => sprintf( __( 'Add New %s', 'bluebird-booking' ), BBE_SUITE_LABEL_SINGULAR ),
					/* translators: %s: singular Suite label. */
					'edit_item'     => sprintf( __( 'Edit %s', 'bluebird-booking' ), BBE_SUITE_LABEL_SINGULAR ),
					/* translators: %s: plural Suite label. */
					'not_found'     => sprintf( __( 'No %s found.', 'bluebird-booking' ), BBE_SUITE_LABEL_PLURAL ),
				),
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => true,
				'show_in_menu'        => 'bluebird-booking',
				'show_in_rest'        => false,
				'has_archive'         => false,
				'rewrite'             => false,
				'query_var'           => false,
				'supports'            => array( 'title', 'editor' ),
				'capability_type'     => array( 'bbe_suite', 'bbe_suites' ),
				'capabilities'        => $capabilities,
				'map_meta_cap'        => true,
			)
		);
	}

	/**
	 * Prevent deletion controls for Suites that already have booking history or
	 * blocks. The removal filters below also protect non-UI WordPress callers.
	 *
	 * @param array  $caps Mapped primitive capabilities.
	 * @param string $cap Requested capability.
	 * @param int    $user_id User ID.
	 * @param array  $args Capability arguments.
	 * @return array
	 */
	public function protect_delete_capability( $caps, $cap, $user_id, $args ) {
		if ( ! is_admin() || 'delete_post' !== $cap || empty( $args[0] ) ) {
			return $caps;
		}
		$post = get_post( (int) $args[0] );
		if ( ! $post || self::POST_TYPE !== $post->post_type ) {
			return $caps;
		}
		$has_records = $this->database->suite_has_records( $post->ID );
		return is_wp_error( $has_records ) || $has_records ? array( 'do_not_allow' ) : $caps;
	}

	/**
	 * @param mixed   $pre Earlier filter result.
	 * @param WP_Post $post Post being trashed.
	 * @param string  $previous_status Previous status.
	 * @return mixed
	 */
	public function protect_trash( $pre, $post, $previous_status ) {
		if ( null !== $pre || self::POST_TYPE !== $post->post_type || isset( $this->removing[ $post->ID ] ) ) {
			return $pre;
		}
		return $this->remove_if_unreferenced( $post, 'trash', false );
	}

	/**
	 * @param mixed   $pre Earlier filter result.
	 * @param WP_Post $post Post being deleted.
	 * @param bool    $force_delete Whether Trash is bypassed.
	 * @return mixed
	 */
	public function protect_delete( $pre, $post, $force_delete ) {
		if ( null !== $pre || self::POST_TYPE !== $post->post_type || isset( $this->removing[ $post->ID ] ) ) {
			return $pre;
		}
		return $this->remove_if_unreferenced( $post, 'delete', $force_delete );
	}

	/**
	 * Keep the Suite lock across both the check and the WordPress removal so a
	 * simultaneous new request cannot be orphaned between those operations.
	 *
	 * @param WP_Post $post Suite post.
	 * @param string  $operation trash or delete.
	 * @param bool    $force_delete Whether Trash is bypassed.
	 * @return WP_Post|false|null
	 */
	private function remove_if_unreferenced( $post, $operation, $force_delete ) {
		$result = $this->database->with_suite_lock(
			$post->ID,
			function () use ( $post, $operation, $force_delete ) {
				$has_records = $this->database->suite_has_records( $post->ID );
				if ( is_wp_error( $has_records ) || $has_records ) {
					return false;
				}
				$this->removing[ $post->ID ] = true;
				try {
					return 'trash' === $operation ? wp_trash_post( $post->ID ) : wp_delete_post( $post->ID, $force_delete );
				} finally {
					unset( $this->removing[ $post->ID ] );
				}
			}
		);
		return is_wp_error( $result ) ? false : $result;
	}

	/** Register the two plugin-specific Suite meta boxes. */
	public function add_meta_boxes() {
		add_meta_box( 'bbbooking_suite_details', __( 'Suite Details', 'bluebird-booking' ), array( $this, 'render_suite_details' ), self::POST_TYPE, 'normal', 'high' );
		add_meta_box( 'bbbooking_booking_details', __( 'Booking Details', 'bluebird-booking' ), array( $this, 'render_booking_details' ), self::POST_TYPE, 'normal', 'high' );
	}

	/**
	 * Enqueue media tools only on the Suite editor.
	 *
	 * @param string $hook Current admin screen hook.
	 * @return void
	 */
	public function enqueue_editor_assets( $hook ) {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || self::POST_TYPE !== $screen->post_type ) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_style( 'bbbooking-admin', BBE_PLUGIN_URL . 'admin/css/admin.css', array(), BBE_VERSION );
		wp_enqueue_script( 'bbbooking-suite-editor', BBE_PLUGIN_URL . 'admin/js/admin.js', array( 'media-views' ), BBE_VERSION, true );
		wp_localize_script(
			'bbbooking-suite-editor',
			'bbbookingSuiteEditor',
			array(
				'title'  => __( 'Choose suite images', 'bluebird-booking' ),
				'use'    => __( 'Use selected images', 'bluebird-booking' ),
				'remove' => __( 'Remove image', 'bluebird-booking' ),
				'up'     => __( 'Move image earlier', 'bluebird-booking' ),
				'down'   => __( 'Move image later', 'bluebird-booking' ),
			)
		);
	}

	/**
	 * Render the six informational fields.
	 *
	 * @param WP_Post $post Suite post.
	 * @return void
	 */
	public function render_suite_details( $post ) {
		wp_nonce_field( 'bbbooking_save_suite', 'bbbooking_suite_nonce' );
		$gallery = get_post_meta( $post->ID, self::META . 'gallery', true );
		$gallery = is_array( $gallery ) ? array_map( 'absint', $gallery ) : array();
		?>
		<p><?php esc_html_e( 'These details are optional and do not change the existing Rooms page.', 'bluebird-booking' ); ?></p>
		<div class="bbbooking-fields">
			<?php $this->number_field( $post->ID, 'bedrooms', __( 'Bedrooms', 'bluebird-booking' ), '1', '0' ); ?>
			<?php $this->number_field( $post->ID, 'beds', __( 'Beds', 'bluebird-booking' ), '1', '0' ); ?>
			<?php $this->number_field( $post->ID, 'bathrooms', __( 'Bathrooms', 'bluebird-booking' ), '0.5', '0' ); ?>
			<?php $this->number_field( $post->ID, 'area_sqft', __( 'Suite size (sq. ft.)', 'bluebird-booking' ), '1', '0' ); ?>
		</div>
		<p class="description"><?php esc_html_e( 'Leave a value blank when it is unknown. Zero bedrooms can be used for a studio.', 'bluebird-booking' ); ?></p>
		<p>
			<label for="bbbooking-amenities"><strong><?php esc_html_e( 'Amenities', 'bluebird-booking' ); ?></strong></label><br>
			<textarea id="bbbooking-amenities" name="bbbooking_amenities" rows="4" class="large-text"><?php echo esc_textarea( get_post_meta( $post->ID, self::META . 'amenities', true ) ); ?></textarea>
			<span class="description"><?php esc_html_e( 'Optional. Enter one amenity per line.', 'bluebird-booking' ); ?></span>
		</p>
		<div class="bbbooking-gallery" data-bbbooking-gallery>
			<label for="bbbooking-gallery-ids"><strong><?php esc_html_e( 'Photo gallery', 'bluebird-booking' ); ?></strong></label>
			<p class="description"><?php esc_html_e( 'Optional. Select images already in the Media Library; no new copies are created.', 'bluebird-booking' ); ?></p>
			<ul class="bbbooking-gallery-list" data-gallery-list>
				<?php foreach ( $gallery as $image_id ) : ?>
					<?php if ( wp_attachment_is_image( $image_id ) ) : ?>
						<li data-id="<?php echo esc_attr( $image_id ); ?>">
							<?php echo wp_get_attachment_image( $image_id, array( 80, 80 ), false, array( 'alt' => '' ) ); ?>
							<button type="button" class="button" data-gallery-action="up" aria-label="<?php esc_attr_e( 'Move image earlier', 'bluebird-booking' ); ?>">&larr;</button>
							<button type="button" class="button" data-gallery-action="down" aria-label="<?php esc_attr_e( 'Move image later', 'bluebird-booking' ); ?>">&rarr;</button>
							<button type="button" class="button" data-gallery-action="remove"><?php esc_html_e( 'Remove image', 'bluebird-booking' ); ?></button>
						</li>
					<?php endif; ?>
				<?php endforeach; ?>
			</ul>
			<p><button type="button" class="button" data-gallery-select><?php esc_html_e( 'Choose images', 'bluebird-booking' ); ?></button></p>
			<input type="text" class="regular-text" id="bbbooking-gallery-ids" name="bbbooking_gallery" value="<?php echo esc_attr( implode( ',', $gallery ) ); ?>" data-gallery-ids aria-describedby="bbbooking-gallery-help">
			<p class="description" id="bbbooking-gallery-help"><?php esc_html_e( 'Image attachment IDs, separated by commas. You can use the media picker instead.', 'bluebird-booking' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Render booking-related fields.
	 *
	 * @param WP_Post $post Suite post.
	 * @return void
	 */
	public function render_booking_details( $post ) {
		?>
		<p><?php esc_html_e( 'A published suite needs a maximum guest count and a minimum stay before it can accept requests.', 'bluebird-booking' ); ?></p>
		<div class="bbbooking-fields">
			<?php $this->number_field( $post->ID, 'max_guests', __( 'Maximum guests', 'bluebird-booking' ), '1', '1' ); ?>
			<?php $this->number_field( $post->ID, 'min_nights', __( 'Minimum nights', 'bluebird-booking' ), '1', '1' ); ?>
			<?php $this->number_field( $post->ID, 'nightly_rate', __( 'Nightly base rate', 'bluebird-booking' ), '0.01', '0' ); ?>
		</div>
		<p class="description"><?php esc_html_e( 'The rate is optional and stored for reference only. This version does not calculate a total, tax, cleaning, weekly rates, or collect payment.', 'bluebird-booking' ); ?></p>
		<?php
	}

	/**
	 * Render one numeric field without filling in an unknown value.
	 *
	 * @param int    $post_id Suite ID.
	 * @param string $key Metadata suffix.
	 * @param string $label Field label.
	 * @param string $step Input step.
	 * @param string $min Input minimum.
	 * @return void
	 */
	private function number_field( $post_id, $key, $label, $step, $min ) {
		$value = get_post_meta( $post_id, self::META . $key, true );
		$id    = 'bbbooking-' . str_replace( '_', '-', $key );
		?>
		<p class="bbbooking-field">
			<label for="<?php echo esc_attr( $id ); ?>"><strong><?php echo esc_html( $label ); ?></strong></label>
			<input type="number" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( 'bbbooking_' . $key ); ?>" value="<?php echo esc_attr( $value ); ?>" min="<?php echo esc_attr( $min ); ?>" step="<?php echo esc_attr( $step ); ?>" class="small-text">
		</p>
		<?php
	}

	/**
	 * Validate and persist Suite fields. Invalid numeric fields are not saved.
	 *
	 * @param int     $post_id Suite ID.
	 * @param WP_Post $post Suite post.
	 * @return void
	 */
	public function save_meta( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( ! isset( $_POST['bbbooking_suite_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['bbbooking_suite_nonce'] ) ), 'bbbooking_save_suite' ) ) {
			return;
		}

		$fields = array(
			'bedrooms'     => 'integer',
			'beds'         => 'integer',
			'bathrooms'    => 'decimal',
			'area_sqft'    => 'integer',
			'max_guests'   => 'positive',
			'min_nights'   => 'positive',
			'nightly_rate' => 'decimal',
		);
		$invalid = false;
		foreach ( $fields as $field => $type ) {
			$name = 'bbbooking_' . $field;
			if ( ! isset( $_POST[ $name ] ) || ! is_scalar( $_POST[ $name ] ) ) {
				continue;
			}
			$value = trim( sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) );
			if ( '' === $value ) {
				delete_post_meta( $post_id, self::META . $field );
				continue;
			}
			$pattern = 'decimal' === $type ? '/^(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,2})?$/' : '/^(?:0|[1-9][0-9]{0,5})$/';
			if ( ! preg_match( $pattern, $value ) || ( 'positive' === $type && (int) $value < 1 ) ) {
				$invalid = true;
				continue;
			}
			update_post_meta( $post_id, self::META . $field, $value );
		}

		if ( isset( $_POST['bbbooking_amenities'] ) && is_scalar( $_POST['bbbooking_amenities'] ) ) {
			update_post_meta( $post_id, self::META . 'amenities', sanitize_textarea_field( wp_unslash( $_POST['bbbooking_amenities'] ) ) );
		}
		if ( isset( $_POST['bbbooking_gallery'] ) && is_scalar( $_POST['bbbooking_gallery'] ) ) {
			$ids    = array_unique( array_filter( array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_POST['bbbooking_gallery'] ) ) ) ) ) );
			$images = array();
			foreach ( array_slice( $ids, 0, 100 ) as $id ) {
				if ( wp_attachment_is_image( $id ) ) {
					$images[] = $id;
				}
			}
			update_post_meta( $post_id, self::META . 'gallery', $images );
		}
		if ( $invalid ) {
			set_transient( 'bbbooking_suite_error_' . get_current_user_id() . '_' . $post_id, 1, MINUTE_IN_SECONDS );
		}
	}

	/** Show configuration or validation notices on the Suite editor. */
	public function editor_notices() {
		$screen = get_current_screen();
		if ( ! $screen || self::POST_TYPE !== $screen->post_type ) {
			return;
		}
		if ( 'edit' === $screen->base ) {
			echo '<div class="notice notice-info"><p>' . esc_html__( 'Suites with booking history or blocked dates cannot be deleted. Set a Suite to draft to stop new requests, and do not recreate the same physical inventory as a different Suite.', 'bluebird-booking' ) . '</p></div>';
			return;
		}
		if ( 'post' !== $screen->base ) {
			return;
		}
		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading the editor screen ID.
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$key = 'bbbooking_suite_error_' . get_current_user_id() . '_' . $post_id;
		if ( get_transient( $key ) ) {
			delete_transient( $key );
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Some numeric fields were invalid and were not changed. Please check their values.', 'bluebird-booking' ) . '</p></div>';
		}
		$post = get_post( $post_id );
		$records = $this->database->suite_has_records( $post_id );
		if ( $records && ! is_wp_error( $records ) ) {
			echo '<div class="notice notice-info"><p>' . esc_html__( 'This Suite has booking history or blocked dates and cannot be deleted. Set it to draft to stop new requests while preserving its records.', 'bluebird-booking' ) . '</p></div>';
		} elseif ( is_wp_error( $records ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $records->get_error_message() ) . '</p></div>';
		}
		if ( $post && 'publish' === $post->post_status && is_wp_error( $this->properties->get_bookable_suite( $post_id ) ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'This suite cannot accept requests until it has a name, a maximum guest count, and a minimum stay.', 'bluebird-booking' ) . '</p></div>';
		}
	}

}
