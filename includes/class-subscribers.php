<?php
/**
 * Newsletter → Subscribers: the newsletter's audience as FluentCRM holds it.
 *
 * The audience is every contact on a mirror list (FluentCRM tab) plus, when the paid
 * module is on, every contact on a paid tier list. Other lists (customers, lead magnets)
 * and tags are left out on purpose. Read-only: FluentCRM stays in charge of contacts,
 * statuses and suppression, and each row links to the contact there.
 *
 * One write action: "Clean up unsubscribed" moves contacts whose FluentCRM status is
 * unsubscribed off the free mirror lists onto an archive list. Status, tags and consent
 * evidence are never touched, and paid tier lists are left alone (the paid module
 * reconciles those). The archive list never counts as an audience list.
 */

namespace FluentHive;

defined( 'ABSPATH' ) || exit;

final class Subscribers {
	const PAGE     = 'fluenthive-subscribers';
	const PER_PAGE = 50;

	/** Option holding the archive list ID, so a renamed list keeps being reused. */
	const ARCHIVE_OPTION = 'fluenthive_unsub_archive_list';
	const CLEAN_ACTION   = 'fluenthive_clean_unsubscribed';
	const BATCH          = 200;

	/** View key => FluentCRM statuses it covers. */
	const VIEWS = array(
		'subscribed'   => array( 'subscribed' ),
		'pending'      => array( 'pending' ),
		'unsubscribed' => array( 'unsubscribed' ),
		'bounced'      => array( 'bounced', 'complained', 'spammed' ),
	);

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 9 );
		add_action( 'admin_post_' . self::CLEAN_ACTION, array( __CLASS__, 'handle_clean' ) );
		// The archive list must never become an audience (mirror or draft) list.
		add_filter( 'pre_update_option_' . Settings::OPTION, array( __CLASS__, 'strip_archive_list' ) );
	}

	public static function strip_archive_list( $value ) {
		$archive = (int) get_option( self::ARCHIVE_OPTION );
		if ( $archive && is_array( $value ) ) {
			foreach ( array( 'mirror_list_ids', 'draft_list_ids' ) as $k ) {
				if ( isset( $value[ $k ] ) && is_array( $value[ $k ] ) ) {
					$value[ $k ] = array_values( array_diff( array_map( 'intval', $value[ $k ] ), array( $archive ) ) );
				}
			}
		}
		return $value;
	}

	/** Archive list ID, or 0. With $create, makes the list on first use. */
	private static function archive_list_id( bool $create = false ): int {
		$id = (int) get_option( self::ARCHIVE_OPTION );
		if ( $id && '' !== CRM_Store::list_name( $id ) ) {
			return $id;
		}
		if ( ! $create ) {
			return 0;
		}
		$id = CRM_Store::create_list( __( 'Newsletter: unsubscribed', 'fluenthive' ), __( 'Moved here by FluentHive cleanup. Status kept.', 'fluenthive' ) );
		if ( $id ) {
			update_option( self::ARCHIVE_OPTION, $id, false );
		}
		return $id;
	}

	/** Mirror lists the cleanup may touch: never a paid tier list, even if it is also a mirror list. */
	private static function clean_list_ids(): array {
		return array_values( array_diff( self::free_list_ids(), self::paid_list_ids() ) );
	}

	/** Unsubscribed contacts still on a free mirror list. */
	private static function cleanup_query( array $exclude = array() ) {
		$ids = self::clean_list_ids();
		$q   = \FluentCrm\App\Models\Subscriber::where( 'status', 'unsubscribed' )->whereHas(
			'lists',
			static function ( $lq ) use ( $ids ) {
				$lq->whereIn( 'fc_lists.id', $ids );
			}
		);
		if ( $exclude ) {
			$q->whereNotIn( 'id', $exclude );
		}
		return $q;
	}

	/** How many contacts a cleanup would move. Changes nothing. */
	public static function cleanup_count(): int {
		if ( ! CRM_Store::available() || ! self::clean_list_ids() ) {
			return 0;
		}
		return (int) self::cleanup_query()->count();
	}

	/**
	 * Move unsubscribed contacts from the free mirror lists to the archive list, in
	 * batches. Only list membership changes: no status, tag or consent writes.
	 *
	 * @return array{moved:int,left:int,list:int}
	 */
	public static function cleanup(): array {
		$free = self::clean_list_ids();
		if ( ! CRM_Store::available() || ! $free ) {
			return array( 'moved' => 0, 'left' => 0, 'list' => 0 );
		}
		$archive = self::archive_list_id( true );
		if ( ! $archive ) {
			return array( 'moved' => 0, 'left' => self::cleanup_count(), 'list' => 0 );
		}
		$moved = 0;
		$seen  = array();
		$start = microtime( true );
		do {
			$batch = self::cleanup_query( $seen )->orderBy( 'id', 'ASC' )->limit( self::BATCH )->get();
			foreach ( $batch as $contact ) {
				$cid    = (int) $contact->id;
				$seen[] = $cid;
				// Re-check right before the write: the status may have changed since the query.
				$fresh = CRM_Store::contact( (string) $contact->email );
				if ( ! $fresh || 'unsubscribed' !== $fresh->subscription_status ) {
					continue;
				}
				CRM_Store::add_to_list( $cid, $archive );
				foreach ( array_intersect( $free, CRM_Store::list_ids_of( $cid ) ) as $lid ) {
					CRM_Store::remove_from_list( $cid, (int) $lid );
				}
				++$moved;
			}
		} while ( count( $batch ) === self::BATCH && microtime( true ) - $start < 20 );
		return array( 'moved' => $moved, 'left' => self::cleanup_count(), 'list' => $archive );
	}

	public static function handle_clean(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'fluenthive' ) );
		}
		check_admin_referer( self::CLEAN_ACTION );
		$r = self::cleanup();
		wp_safe_redirect( self::url( array( 'cleaned' => $r['moved'], 'left' => $r['left'] ) ) );
		exit;
	}

	public static function menu(): void {
		add_submenu_page( 'edit.php?post_type=' . Issues::TYPE, __( 'Subscribers', 'fluenthive' ), __( 'Subscribers', 'fluenthive' ), 'manage_options', self::PAGE, array( __CLASS__, 'screen' ) );
	}

	/** @return int[] */
	private static function free_list_ids(): array {
		$archive = (int) get_option( self::ARCHIVE_OPTION );
		return array_values( array_diff( array_filter( array_map( 'intval', (array) Settings::get( 'mirror_list_ids' ) ) ), array( $archive ) ) );
	}

	/** @return int[] */
	private static function paid_list_ids(): array {
		return class_exists( '\FluentHive\Modules\Paid\Plans' ) ? array_map( 'intval', \FluentHive\Modules\Paid\Plans::tier_list_ids() ) : array();
	}

	/** Audience lists: list ID => array{ name, paid }. */
	private static function audience(): array {
		$names = CRM_Store::lists();
		$out   = array();
		foreach ( self::free_list_ids() as $id ) {
			if ( isset( $names[ $id ] ) ) {
				$out[ $id ] = array( 'name' => $names[ $id ], 'paid' => false );
			}
		}
		foreach ( self::paid_list_ids() as $id ) {
			if ( isset( $names[ $id ] ) ) {
				$out[ $id ] = array( 'name' => $names[ $id ], 'paid' => true );
			}
		}
		return $out;
	}

	private static function url( array $args = array() ): string {
		return add_query_arg( $args, admin_url( 'edit.php?post_type=' . Issues::TYPE . '&page=' . self::PAGE ) );
	}

	/** Base query: contacts on any of the lists, optionally searched. */
	private static function query( array $list_ids, string $search ) {
		$q = \FluentCrm\App\Models\Subscriber::whereHas(
			'lists',
			static function ( $lq ) use ( $list_ids ) {
				$lq->whereIn( 'fc_lists.id', $list_ids );
			}
		);
		if ( '' !== $search ) {
			$like = '%' . $search . '%';
			$q->where(
				static function ( $sq ) use ( $like ) {
					$sq->where( 'email', 'LIKE', $like )->orWhere( 'first_name', 'LIKE', $like )->orWhere( 'last_name', 'LIKE', $like );
				}
			);
		}
		return $q;
	}

	public static function screen(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'fluenthive' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
		$view   = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$view   = isset( self::VIEWS[ $view ] ) ? $view : '';
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$list   = isset( $_GET['list'] ) ? absint( $_GET['list'] ) : 0;
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable

		echo '<div class="wrap"><h1 class="wp-heading-inline">' . esc_html__( 'Subscribers', 'fluenthive' ) . '</h1>';
		if ( CRM_Store::available() ) {
			echo ' <a class="page-title-action" href="' . esc_url( admin_url( 'admin.php?page=fluentcrm-admin#/subscribers' ) ) . '">' . esc_html__( 'Open FluentCRM', 'fluenthive' ) . '</a>';
		}
		echo '<hr class="wp-header-end">';

		if ( ! CRM_Store::available() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'FluentCRM is not active. Subscribers live in FluentCRM, so activate it to see them here.', 'fluenthive' ) . '</p></div></div>';
			return;
		}
		$audience = self::audience();
		if ( ! $audience ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'No newsletter list is set yet. Choose your newsletter list under Mirror lists, and this screen will show everyone on it.', 'fluenthive' ) . ' <a href="' . esc_url( admin_url( 'edit.php?post_type=' . Issues::TYPE . '&page=fluenthive&tab=fluentcrm' ) ) . '">' . esc_html__( 'Open the FluentCRM settings', 'fluenthive' ) . '</a></p></div></div>';
			return;
		}

		$ids = ( $list && isset( $audience[ $list ] ) ) ? array( $list ) : array_keys( $audience );
		if ( ! in_array( $list, $ids, true ) ) {
			$list = 0;
		}

		echo '<p class="description">' . esc_html__( 'Everyone on your newsletter lists in FluentCRM:', 'fluenthive' ) . ' ';
		$labels = array();
		foreach ( $audience as $a ) {
			$labels[] = $a['name'] . ' (' . ( $a['paid'] ? __( 'paid', 'fluenthive' ) : __( 'free', 'fluenthive' ) ) . ')';
		}
		echo esc_html( implode( ', ', $labels ) ) . '. ' . esc_html__( 'Other lists and tags are not counted.', 'fluenthive' ) . '</p>';

		$archive = self::archive_list_id();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only result of the nonce-checked action.
		if ( isset( $_GET['cleaned'] ) ) {
			$n    = absint( $_GET['cleaned'] );
			$left = isset( $_GET['left'] ) ? absint( $_GET['left'] ) : 0;
			/* translators: 1: number of contacts, 2: list name */
			$msg = sprintf( _n( 'Moved %1$s unsubscribed contact to %2$s.', 'Moved %1$s unsubscribed contacts to %2$s.', $n, 'fluenthive' ), number_format_i18n( $n ), $archive ? CRM_Store::list_name( $archive ) : __( 'the archive list', 'fluenthive' ) );
			if ( $left ) {
				/* translators: %s: number of contacts */
				$msg .= ' ' . sprintf( __( '%s are still to move. Run the cleanup again to finish.', 'fluenthive' ), number_format_i18n( $left ) );
			}
			echo '<div class="notice notice-' . ( $left ? 'warning' : 'success' ) . ' is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
		}
		// phpcs:enable
		$to_clean = self::cleanup_count();
		$archived = $archive ? (int) \FluentCrm\App\Models\Subscriber::whereHas(
			'lists',
			static function ( $lq ) use ( $archive ) {
				$lq->where( 'fc_lists.id', $archive );
			}
		)->count() : 0;
		if ( $to_clean || $archived ) {
			echo '<div class="fh-sub-clean">';
			if ( $archived ) {
				/* translators: 1: number of contacts, 2: list name */
				echo '<p>' . esc_html( sprintf( _n( '%1$s contact archived in %2$s.', '%1$s contacts archived in %2$s.', $archived, 'fluenthive' ), number_format_i18n( $archived ), CRM_Store::list_name( $archive ) ) ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=fluentcrm-admin#/lists/' . $archive ) ) . '">' . esc_html__( 'View in FluentCRM', 'fluenthive' ) . '</a></p>';
			}
			if ( $to_clean ) {
				$list_name = $archive ? CRM_Store::list_name( $archive ) : __( 'Newsletter: unsubscribed', 'fluenthive' );
				/* translators: 1: number of contacts, 2: list name */
				$confirm = sprintf( __( 'Move %1$s unsubscribed contacts off your free newsletter lists and onto "%2$s"?', 'fluenthive' ) . "\n\n" . __( 'Their unsubscribed status, tags and consent records stay exactly as they are. Paid subscriber lists are not touched. You can move anyone back in FluentCRM.', 'fluenthive' ), number_format_i18n( $to_clean ), $list_name );
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return window.confirm(' . esc_attr( wp_json_encode( $confirm ) ) . ');">';
				echo '<input type="hidden" name="action" value="' . esc_attr( self::CLEAN_ACTION ) . '">';
				wp_nonce_field( self::CLEAN_ACTION );
				/* translators: %s: number of contacts */
				echo '<button type="submit" class="button">' . esc_html( sprintf( _n( 'Clean up %s unsubscribed contact', 'Clean up %s unsubscribed contacts', $to_clean, 'fluenthive' ), number_format_i18n( $to_clean ) ) ) . '</button> ';
				/* translators: %s: list name */
				echo '<span class="description">' . esc_html( sprintf( __( 'Moves them to %s and keeps their unsubscribed status.', 'fluenthive' ), $list_name ) ) . '</span>';
				echo '</form>';
			}
			echo '</div>';
		}

		// Status views with counts (search and list filter applied).
		$total  = self::query( $ids, $search )->count();
		$counts = array();
		foreach ( self::VIEWS as $key => $statuses ) {
			$counts[ $key ] = self::query( $ids, $search )->whereIn( 'status', $statuses )->count();
		}
		$names = array(
			''             => __( 'All', 'fluenthive' ),
			'subscribed'   => __( 'Subscribed', 'fluenthive' ),
			'pending'      => __( 'Pending', 'fluenthive' ),
			'unsubscribed' => __( 'Unsubscribed', 'fluenthive' ),
			'bounced'      => __( 'Bounced or complained', 'fluenthive' ),
		);
		$keep  = array_filter( array( 'list' => $list ?: null, 's' => '' !== $search ? $search : null ) );
		$links = array();
		foreach ( $names as $key => $label ) {
			$n = '' === $key ? $total : $counts[ $key ];
			if ( 'bounced' === $key && ! $n ) {
				continue;
			}
			$links[] = sprintf( '<li><a href="%s"%s>%s <span class="count">(%s)</span></a></li>', esc_url( self::url( $keep + ( $key ? array( 'status' => $key ) : array() ) ) ), $key === $view ? ' class="current" aria-current="page"' : '', esc_html( $label ), esc_html( number_format_i18n( $n ) ) );
		}
		echo '<ul class="subsubsub">' . implode( ' | ', $links ) . '</ul>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.

		// Filters: search + list.
		echo '<form method="get" style="clear:both;padding-top:6px">';
		echo '<input type="hidden" name="post_type" value="' . esc_attr( Issues::TYPE ) . '"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '">';
		if ( $view ) {
			echo '<input type="hidden" name="status" value="' . esc_attr( $view ) . '">';
		}
		echo '<p class="search-box"><label class="screen-reader-text" for="fh-sub-search">' . esc_html__( 'Search subscribers', 'fluenthive' ) . '</label><input type="search" id="fh-sub-search" name="s" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'Email or name', 'fluenthive' ) . '"> <input type="submit" class="button" value="' . esc_attr__( 'Search', 'fluenthive' ) . '"></p>';
		if ( count( $audience ) > 1 ) {
			echo '<div class="tablenav top"><div class="alignleft actions"><label class="screen-reader-text" for="fh-sub-list">' . esc_html__( 'Filter by list', 'fluenthive' ) . '</label><select id="fh-sub-list" name="list"><option value="0">' . esc_html__( 'All newsletter lists', 'fluenthive' ) . '</option>';
			foreach ( $audience as $id => $a ) {
				echo '<option value="' . esc_attr( (string) $id ) . '"' . selected( $list, $id, false ) . '>' . esc_html( $a['name'] . ' (' . ( $a['paid'] ? __( 'paid', 'fluenthive' ) : __( 'free', 'fluenthive' ) ) . ')' ) . '</option>';
			}
			echo '</select> <input type="submit" class="button" value="' . esc_attr__( 'Filter', 'fluenthive' ) . '"></div></div>';
		}
		echo '</form>';

		// Rows.
		$q = self::query( $ids, $search );
		if ( $view ) {
			$q->whereIn( 'status', self::VIEWS[ $view ] );
		}
		$found = $view ? $counts[ $view ] : $total;
		$pages = max( 1, (int) ceil( $found / self::PER_PAGE ) );
		$paged = min( $paged, $pages );
		$rows  = $q->with( 'lists' )->orderBy( 'id', 'DESC' )->offset( ( $paged - 1 ) * self::PER_PAGE )->limit( self::PER_PAGE )->get();

		$pager = paginate_links(
			array(
				'base'      => add_query_arg( 'paged', '%#%', self::url( $keep + ( $view ? array( 'status' => $view ) : array() ) ) ),
				'format'    => '',
				'current'   => $paged,
				'total'     => $pages,
				'prev_text' => '&lsaquo;',
				'next_text' => '&rsaquo;',
			)
		);
		/* translators: %s: number of contacts */
		$summary = '<span class="displaying-num">' . esc_html( sprintf( _n( '%s contact', '%s contacts', $found, 'fluenthive' ), number_format_i18n( $found ) ) ) . '</span>';
		echo '<div class="tablenav top"><div class="tablenav-pages">' . $summary . ( $pager ? ' <span class="pagination-links">' . $pager . '</span>' : '' ) . '</div><br class="clear"></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core paginate_links output.

		echo '<table class="wp-list-table widefat fixed striped"><thead><tr><th scope="col" style="width:30%">' . esc_html__( 'Email', 'fluenthive' ) . '</th><th scope="col">' . esc_html__( 'Name', 'fluenthive' ) . '</th><th scope="col" style="width:12%">' . esc_html__( 'Status', 'fluenthive' ) . '</th><th scope="col">' . esc_html__( 'Lists', 'fluenthive' ) . '</th><th scope="col" style="width:12%">' . esc_html__( 'Added', 'fluenthive' ) . '</th></tr></thead><tbody>';
		if ( ! count( $rows ) ) {
			echo '<tr><td colspan="5">' . esc_html( '' !== $search ? __( 'No subscribers match that search.', 'fluenthive' ) : __( 'No subscribers here yet.', 'fluenthive' ) ) . '</td></tr>';
		}
		foreach ( $rows as $c ) {
			$name  = trim( $c->first_name . ' ' . $c->last_name );
			$lists = array();
			foreach ( $c->lists as $l ) {
				$lid = (int) $l->id;
				if ( isset( $audience[ $lid ] ) ) {
					$lists[] = esc_html( $audience[ $lid ]['name'] ) . ( $audience[ $lid ]['paid'] ? ' <span class="fh-sub-paid">' . esc_html__( 'Paid', 'fluenthive' ) . '</span>' : '' );
				}
			}
			$added = $c->created_at ? mysql2date( get_option( 'date_format' ), (string) $c->created_at ) : '';
			printf(
				'<tr><td><strong><a href="%s">%s</a></strong></td><td>%s</td><td><span class="fh-sub-status fh-sub-status--%s">%s</span></td><td>%s</td><td>%s</td></tr>',
				esc_url( admin_url( 'admin.php?page=fluentcrm-admin#/subscribers/' . (int) $c->id ) ),
				esc_html( $c->email ),
				'' !== $name ? esc_html( $name ) : '&mdash;',
				esc_attr( sanitize_html_class( (string) $c->status ) ),
				esc_html( ucfirst( (string) $c->status ) ),
				implode( ', ', $lists ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				esc_html( $added )
			);
		}
		echo '</tbody></table>';
		if ( $pager ) {
			echo '<div class="tablenav bottom"><div class="tablenav-pages"><span class="pagination-links">' . $pager . '</span></div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core paginate_links output.
		}
		echo '<style>.fh-sub-status{display:inline-block;padding:1px 8px;border-radius:999px;background:#f0f0f1;font-size:13px}.fh-sub-status--subscribed{background:#edfaef;color:#00631f}.fh-sub-status--pending{background:#fcf9e8;color:#7a5b00}.fh-sub-status--unsubscribed,.fh-sub-status--bounced,.fh-sub-status--complained,.fh-sub-status--spammed{background:#fcf0f1;color:#8a2424}.fh-sub-paid{display:inline-block;margin-left:4px;padding:0 6px;border-radius:4px;background:#2271b1;color:#fff;font-size:12px}.fh-sub-clean{margin:12px 0 4px;padding:10px 12px;background:#fff;border:1px solid #c3c4c7;border-left:4px solid #72aee6}.fh-sub-clean p{margin:0 0 8px}.fh-sub-clean p:last-child{margin:0}.tablenav-pages .page-numbers{display:inline-block;min-width:28px;padding:2px 6px;text-align:center}</style>';
		echo '</div>';
	}
}
