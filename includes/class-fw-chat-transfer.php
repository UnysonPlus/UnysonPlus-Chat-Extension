<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * Chat → Import / Export.
 *
 * Export:
 *   CSV  — one row per message (conversation, visitor, name, email, IP, page, browser, status,
 *          started, sender, author, message, sent), for a spreadsheet.
 *   JSON — format "unysonplus-chat" v1: every setting plus every conversation with its messages,
 *          to move the whole set-up to another site.
 * Import takes either file back. Conversations get new numbers on the receiving site; their
 * times, senders and texts are kept as they were. A conversation that is already there (same
 * start time, IP, email and first message) is skipped, so importing the same file twice adds
 * nothing. Settings are imported only from JSON, and only when asked.
 */
class FW_Chat_Transfer {

	const FORMAT = 'unysonplus-chat';

	const CSV_COLUMNS = array( 'conversation', 'visitor', 'name', 'email', 'ip', 'page_url', 'page_title', 'browser', 'status', 'started', 'sender', 'author', 'message', 'sent' );

	/**
	 * @param string $kind csv | json
	 * @return string
	 */
	public static function export_url( $kind ) {
		return wp_nonce_url( add_query_arg( 'fw-chat-export', $kind, FW_Chat_Admin::page_url( 'transfer' ) ), 'fw_chat_export' );
	}

	/** @return array Every conversation with its messages, oldest first. */
	private static function all_threads() {
		global $wpdb;
		$t   = FW_Chat_Store::threads_table();
		$out = array();
		foreach ( (array) $wpdb->get_results( "SELECT * FROM {$t} ORDER BY id ASC" ) as $th ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$msgs = array();
			foreach ( FW_Chat_Store::messages( (int) $th->id ) as $m ) {
				$author = '';
				if ( $m->sender === 'agent' && (int) $m->user_id ) {
					$u      = get_userdata( (int) $m->user_id );
					$author = $u ? $u->user_login : '';
				}
				$msgs[] = array(
					'sender' => (string) $m->sender,
					'author' => $author,
					'body'   => (string) $m->body,
					'sent'   => (string) $m->created_at,
				);
			}
			$out[] = array(
				'conversation' => (int) $th->id,
				'name'         => (string) $th->name,
				'email'        => (string) $th->email,
				'ip'           => (string) $th->ip,
				'page_url'     => (string) $th->page_url,
				'page_title'   => (string) $th->page_title,
				'browser'      => (string) $th->user_agent,
				'status'       => (string) $th->status,
				'started'      => (string) $th->created_at,
				'messages'     => $msgs,
			);
		}
		return $out;
	}

	/**
	 * Stream the export file.
	 *
	 * @param string            $kind
	 * @param FW_Extension_Chat $ext
	 */
	public static function download( $kind, $ext ) {
		$stamp   = gmdate( 'Y-m-d' );
		$threads = self::all_threads();
		nocache_headers();
		if ( $kind === 'json' ) {
			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="chat-' . $stamp . '.json"' );
			/** Filters the JSON export; another extension can add its own data (e.g. the AI Assistant's knowledge files). */
			$data = (array) apply_filters( 'fw_ext_chat_export_data', array(
				'format'        => self::FORMAT,
				'version'       => 1,
				'exported'      => gmdate( 'c' ),
				'times'         => 'UTC',
				'settings'      => $ext->get_values(),
				'conversations' => $threads,
			), $ext );
			echo wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			return;
		}
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="chat-' . $stamp . '.csv"' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" ); // so spreadsheet apps read UTF-8
		fputcsv( $out, self::CSV_COLUMNS );
		foreach ( $threads as $th ) {
			foreach ( $th['messages'] as $m ) {
				fputcsv( $out, array(
					$th['conversation'],
					/* translators: %d: conversation number */
					sprintf( __( 'Visitor %d', 'fw' ), $th['conversation'] ),
					$th['name'], $th['email'], $th['ip'], $th['page_url'], $th['page_title'], $th['browser'],
					$th['status'], $th['started'], $m['sender'], $m['author'], self::csv_safe( $m['body'] ), $m['sent'],
				) );
			}
		}
		fclose( $out );
	}

	/**
	 * Keep a spreadsheet from running a message that starts like a formula; import undoes it.
	 *
	 * @param string $s
	 * @return string
	 */
	private static function csv_safe( $s ) {
		return preg_match( '/^[=+\-@\t\r]/', $s ) ? "'" . $s : $s;
	}

	/**
	 * @param array             $file           an entry of $_FILES
	 * @param bool              $with_settings  also import settings (JSON only)
	 * @param FW_Extension_Chat $ext
	 * @return array notice { type, text }
	 */
	public static function import_upload( $file, $with_settings, $ext ) {
		if ( empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return array( 'type' => 'error', 'text' => __( 'Choose a CSV or JSON file exported from a Unyson+ chat.', 'fw' ) );
		}
		$raw = (string) file_get_contents( $file['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$raw = preg_replace( '/^\xEF\xBB\xBF/', '', $raw );
		$json = json_decode( $raw, true );
		if ( is_array( $json ) ) {
			if ( ( $json['format'] ?? '' ) !== self::FORMAT ) {
				return array( 'type' => 'error', 'text' => __( 'This JSON file is not a Unyson+ chat export.', 'fw' ) );
			}
			$result = self::import_data( $json, $with_settings, $ext );
		} else {
			$threads = self::parse_csv( $raw );
			if ( $threads === null ) {
				return array( 'type' => 'error', 'text' => __( 'This CSV file does not have the columns of a Unyson+ chat export.', 'fw' ) );
			}
			$result = self::import_data( array( 'conversations' => $threads ), false, $ext );
		}
		/* translators: 1: conversations added, 2: conversations skipped */
		$text = sprintf( __( 'Imported %1$d conversation(s); %2$d were already here and were skipped.', 'fw' ), $result['added'], $result['skipped'] );
		if ( $result['settings'] ) {
			$text .= ' ' . __( 'Settings imported.', 'fw' );
		}
		return array( 'type' => 'success', 'text' => $text );
	}

	/**
	 * @param string $raw
	 * @return array|null conversations in the JSON shape, or null when it is not a chat CSV
	 */
	public static function parse_csv( $raw ) {
		$raw = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $raw );
		$fh  = fopen( 'php://temp', 'r+' );
		fwrite( $fh, $raw );
		rewind( $fh );
		$head = fgetcsv( $fh );
		if ( ! $head || array_diff( array( 'conversation', 'sender', 'message', 'sent' ), $head ) ) {
			fclose( $fh );
			return null;
		}
		$col     = array_flip( $head );
		$get     = function ( $row, $k ) use ( $col ) {
			return isset( $col[ $k ], $row[ $col[ $k ] ] ) ? (string) $row[ $col[ $k ] ] : '';
		};
		$threads = array();
		while ( ( $row = fgetcsv( $fh ) ) !== false ) {
			$id = $get( $row, 'conversation' );
			if ( $id === '' ) {
				continue;
			}
			if ( ! isset( $threads[ $id ] ) ) {
				$threads[ $id ] = array(
					'name'       => $get( $row, 'name' ),
					'email'      => $get( $row, 'email' ),
					'ip'         => $get( $row, 'ip' ),
					'page_url'   => $get( $row, 'page_url' ),
					'page_title' => $get( $row, 'page_title' ),
					'browser'    => $get( $row, 'browser' ),
					'status'     => $get( $row, 'status' ),
					'started'    => $get( $row, 'started' ),
					'messages'   => array(),
				);
			}
			$body = $get( $row, 'message' );
			if ( preg_match( "/^'[=+\-@\t\r]/", $body ) ) {
				$body = substr( $body, 1 );
			}
			$threads[ $id ]['messages'][] = array(
				'sender' => $get( $row, 'sender' ),
				'author' => $get( $row, 'author' ),
				'body'   => $body,
				'sent'   => $get( $row, 'sent' ),
			);
		}
		fclose( $fh );
		return array_values( $threads );
	}

	/**
	 * @param string $s
	 * @return string A MySQL UTC datetime, or now.
	 */
	private static function datetime( $s ) {
		$ts = strtotime( (string) $s . ( preg_match( '/[zZ]|[+-]\d\d:?\d\d$/', (string) $s ) ? '' : ' UTC' ) );
		return gmdate( 'Y-m-d H:i:s', $ts ? $ts : time() );
	}

	/**
	 * @param array             $data { settings?, conversations? }
	 * @param bool              $with_settings
	 * @param FW_Extension_Chat $ext
	 * @return array { added, skipped, settings }
	 */
	public static function import_data( array $data, $with_settings, $ext ) {
		global $wpdb;
		FW_Chat_Store::maybe_install();
		$t      = FW_Chat_Store::threads_table();
		$m      = FW_Chat_Store::messages_table();
		$added  = 0;
		$skip   = 0;
		$set_ok = false;

		if ( $with_settings && ! empty( $data['settings'] ) && is_array( $data['settings'] ) ) {
			$known = array_keys( fw_extract_only_options( $ext->get_settings_tabs() ) );
			$ext->save_values( array_intersect_key( $data['settings'], array_flip( $known ) ) );
			$set_ok = true;
		}
		/** Fires on import, so an extension that added data to the export can read it back. */
		do_action( 'fw_ext_chat_import_data', $data, $with_settings, $ext );

		foreach ( (array) ( $data['conversations'] ?? array() ) as $c ) {
			$msgs = array_values( array_filter( (array) ( $c['messages'] ?? array() ), 'is_array' ) );
			if ( ! $msgs ) {
				continue;
			}
			$started = self::datetime( $c['started'] ?? ( $msgs[0]['sent'] ?? '' ) );
			$ip      = FW_Chat_Store::clip( (string) ( $c['ip'] ?? '' ), 64 );
			$email   = sanitize_email( (string) ( $c['email'] ?? '' ) );
			$first   = (string) ( $msgs[0]['body'] ?? '' );

			$dupe = $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT t.id FROM {$t} t JOIN {$m} m ON m.thread_id = t.id WHERE t.created_at = %s AND t.ip = %s AND t.email = %s AND m.body = %s LIMIT 1",
				$started, $ip, $email, $first
			) );
			if ( $dupe ) {
				$skip++;
				continue;
			}

			$last = $started;
			$wpdb->insert( $t, array(
				'token_hash'      => FW_Chat_Store::hash_token( wp_generate_password( 40, false, false ) ),
				'status'          => ( $c['status'] ?? '' ) === 'closed' ? 'closed' : 'open',
				'name'            => FW_Chat_Store::clip( sanitize_text_field( (string) ( $c['name'] ?? '' ) ), 190 ),
				'email'           => FW_Chat_Store::clip( $email, 190 ),
				'ip'              => $ip,
				'user_agent'      => FW_Chat_Store::clip( sanitize_text_field( (string) ( $c['browser'] ?? '' ) ), 255 ),
				'page_url'        => FW_Chat_Store::clip( esc_url_raw( (string) ( $c['page_url'] ?? '' ) ), 2048 ),
				'page_title'      => FW_Chat_Store::clip( sanitize_text_field( (string) ( $c['page_title'] ?? '' ) ), 255 ),
				'last_message_at' => $started,
				'created_at'      => $started,
			) );
			$tid = (int) $wpdb->insert_id;
			if ( ! $tid ) {
				continue;
			}
			foreach ( $msgs as $msg ) {
				$sender = in_array( $msg['sender'] ?? '', array( 'visitor', 'agent', 'system' ), true ) ? $msg['sender'] : 'visitor';
				$user   = 0;
				if ( $sender === 'agent' && ! empty( $msg['author'] ) ) {
					$u    = get_user_by( 'login', (string) $msg['author'] );
					$user = $u ? (int) $u->ID : 0;
				}
				$sent = self::datetime( $msg['sent'] ?? '' );
				$wpdb->insert( $m, array(
					'thread_id'  => $tid,
					'sender'     => $sender,
					'user_id'    => $user,
					'body'       => wp_strip_all_tags( (string) ( $msg['body'] ?? '' ) ),
					'created_at' => $sent,
				) );
				if ( $sent > $last ) {
					$last = $sent;
				}
			}
			$wpdb->update( $t, array( 'last_message_at' => $last ), array( 'id' => $tid ) );
			$added++;
		}
		return array( 'added' => $added, 'skipped' => $skip, 'settings' => $set_ok );
	}

	/**
	 * @param FW_Extension_Chat $ext
	 */
	public static function render( $ext ) {
		global $wpdb;
		$t     = FW_Chat_Store::threads_table();
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		?>
		<div class="fw-chat-transfer">
			<div class="postbox"><div class="inside">
				<h2><?php esc_html_e( 'Export', 'fw' ); ?></h2>
				<p>
					<?php
					/* translators: %d: number of conversations */
					echo esc_html( sprintf( _n( '%d conversation is stored.', '%d conversations are stored.', $count, 'fw' ), $count ) );
					?>
				</p>
				<p>
					<a class="button button-primary" href="<?php echo esc_url( self::export_url( 'csv' ) ); ?>"><?php esc_html_e( 'Download conversations (CSV)', 'fw' ); ?></a>
					<a class="button" href="<?php echo esc_url( self::export_url( 'json' ) ); ?>"><?php esc_html_e( 'Download everything (JSON)', 'fw' ); ?></a>
				</p>
				<p class="description"><?php esc_html_e( 'CSV: one row per message, to open in a spreadsheet. JSON: every setting and every conversation, to move the chat to another site. Times are in UTC. Both files hold visitors\' personal data (emails, IP addresses): store them with care.', 'fw' ); ?></p>
			</div></div>

			<div class="postbox"><div class="inside">
				<h2><?php esc_html_e( 'Import', 'fw' ); ?></h2>
				<form method="post" enctype="multipart/form-data" action="">
					<?php wp_nonce_field( 'fw_chat_import' ); ?>
					<p><input type="file" name="fw_chat_file" accept=".csv,.json,text/csv,application/json" required></p>
					<p><label><input type="checkbox" name="fw_chat_import_settings" value="1"> <?php esc_html_e( 'Also replace the settings with the ones in the file (JSON only)', 'fw' ); ?></label></p>
					<p><button type="submit" name="fw_chat_import" value="1" class="button button-primary"><?php esc_html_e( 'Import', 'fw' ); ?></button></p>
				</form>
				<p class="description"><?php esc_html_e( 'Takes a CSV or JSON file exported here. Conversations already on this site are skipped, so importing a file twice adds nothing.', 'fw' ); ?></p>
			</div></div>
		</div>
		<?php
	}
}
