<?php
/**
 * Beheer in wp-admin: Inbox (live gesprekken), Leerlijst, Bot-kennis (FAQ) en Instellingen.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPSLC_Admin {

	const CAP = 'manage_woocommerce';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		foreach ( array( 'save_faq', 'delete_faq', 'toggle_faq', 'import', 'export', 'learn_attach', 'learn_status', 'save_settings', 'reimport_start' ) as $a ) {
			add_action( 'admin_post_wpslc_' . $a, array( __CLASS__, 'handle_' . $a ) );
		}
	}

	private static function cap() {
		return current_user_can( self::CAP ) ? self::CAP : 'manage_options';
	}

	private static function guard( $action ) {
		if ( ! ( current_user_can( self::CAP ) || current_user_can( 'manage_options' ) ) ) {
			wp_die( 'Geen toegang.' );
		}
		check_admin_referer( 'wpslc_' . $action );
	}

	private static function back( $page, $args = array() ) {
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=' . $page ) ) );
		exit;
	}

	private static function post( $key, $default = '' ) {
		return isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : $default; // phpcs:ignore WordPress.Security
	}

	/* ------------------------------------------------------------------ *
	 * Menu en assets
	 * ------------------------------------------------------------------ */

	public static function menu() {
		$open   = WPSLC_Store::open_conv_count();
		$bubble = $open ? ' <span class="awaiting-mod">' . (int) $open . '</span>' : '';
		$cap    = self::cap();

		add_menu_page( 'Live chat', 'Live chat' . $bubble, $cap, 'wpslc-chat', array( __CLASS__, 'page_inbox' ), 'dashicons-format-chat', 56 );
		add_submenu_page( 'wpslc-chat', 'Inbox', 'Inbox' . $bubble, $cap, 'wpslc-chat', array( __CLASS__, 'page_inbox' ) );

		$learn = WPSLC_Store::learn_open_count();
		add_submenu_page( 'wpslc-chat', 'Leerlijst', 'Leerlijst' . ( $learn ? ' <span class="awaiting-mod">' . (int) $learn . '</span>' : '' ), $cap, 'wpslc-learn', array( __CLASS__, 'page_learn' ) );
		add_submenu_page( 'wpslc-chat', 'Bot-kennis (FAQ)', 'Bot-kennis (FAQ)', $cap, 'wpslc-faq', array( __CLASS__, 'page_faq' ) );
		add_submenu_page( 'wpslc-chat', 'Instellingen', 'Instellingen', $cap, 'wpslc-settings', array( __CLASS__, 'page_settings' ) );
	}

	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, 'wpslc-' ) ) {
			return;
		}
		wp_enqueue_style( 'wpslc-admin', WPSLC_URL . 'assets/admin.css', array(), WPSLC_VERSION );
		wp_enqueue_script( 'wpslc-matcher', WPSLC_URL . 'assets/matcher.js', array(), WPSLC_VERSION, true );
		wp_enqueue_script( 'wpslc-admin', WPSLC_URL . 'assets/admin.js', array( 'wpslc-matcher' ), WPSLC_VERSION, true );

		$faqs = array();
		foreach ( WPSLC_Store::get_faqs( true ) as $f ) {
			$faqs[] = array(
				'id'       => (int) $f['id'],
				'question' => $f['question'],
				'triggers' => WPSLC_Store::clean_triggers( $f['triggers'] ),
			);
		}
		wp_localize_script(
			'wpslc-admin',
			'WPSLC_ADMIN',
			array(
				'api'       => esc_url_raw( rest_url( 'wpslc/v1/admin/' ) ),
				'nonce'     => wp_create_nonce( 'wp_rest' ),
				'faqs'      => $faqs,
				'threshold' => (float) WPSLC_Store::settings()['threshold'],
				'openConv'  => isset( $_GET['conv'] ) ? absint( $_GET['conv'] ) : 0, // phpcs:ignore WordPress.Security.NonceVerification
				'faqUrl'    => admin_url( 'admin.php?page=wpslc-faq' ),
				'siteName'  => WPSLC_Store::settings()['bot_name'],
			)
		);
	}

	/* ------------------------------------------------------------------ *
	 * Pagina: Inbox
	 * ------------------------------------------------------------------ */

	public static function page_inbox() {
		$sum   = WPSLC_Store::stats_sum( 30 );
		$total = $sum['answered'] + $sum['unmatched'];
		$rate  = $total ? round( 100 * $sum['answered'] / $total ) : 0;
		?>
		<div class="wrap wpslc-wrap">
			<h1>Live chat</h1>
			<div class="wpslc-kpis">
				<div><strong><?php echo esc_html( $rate ); ?>%</strong><span>door de bot beantwoord (30 dagen)</span></div>
				<div><strong><?php echo esc_html( $sum['answered'] ); ?></strong><span>bot-antwoorden</span></div>
				<div><strong><?php echo esc_html( $sum['unmatched'] ); ?></strong><span>niet herkend</span></div>
				<div><strong><?php echo esc_html( $sum['escalated'] ); ?></strong><span>naar medewerker</span></div>
				<div><strong><?php echo esc_html( WPSLC_Store::learn_open_count() ); ?></strong><span><a href="<?php echo esc_url( admin_url( 'admin.php?page=wpslc-learn' ) ); ?>">op de leerlijst</a></span></div>
			</div>
			<p class="wpslc-online-note">Zolang deze pagina open staat, zien klanten dat er een medewerker <strong>online</strong> is en kun je live meechatten.
				<button type="button" class="button button-small" id="wpslc-notify-btn">Bureaubladmeldingen aanzetten</button></p>

			<div class="wpslc-inbox">
				<aside class="wpslc-list">
					<div class="wpslc-filter">
						<select id="wpslc-filter">
							<option value="">Open + beantwoord</option>
							<option value="open">Alleen open</option>
							<option value="closed">Gesloten</option>
						</select>
					</div>
					<ul id="wpslc-convs"><li class="wpslc-empty">Laden…</li></ul>
				</aside>
				<section class="wpslc-conv" id="wpslc-conv">
					<div class="wpslc-empty-state">Kies links een gesprek.</div>
				</section>
			</div>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ *
	 * Pagina: Leerlijst
	 * ------------------------------------------------------------------ */

	public static function page_learn() {
		$status = isset( $_GET['status'] ) && in_array( $_GET['status'], array( 'new', 'done', 'ignored' ), true ) ? sanitize_key( $_GET['status'] ) : 'new'; // phpcs:ignore WordPress.Security.NonceVerification
		$items  = WPSLC_Store::learn_items( $status );
		$faqs   = WPSLC_Store::get_faqs( false );
		$kinds  = array(
			'unmatched' => array( 'Niet herkend', 'De bot had geen antwoord.' ),
			'unhelpful' => array( 'Duim omlaag', 'Klant vond dit antwoord niet goed:' ),
			'picked'    => array( 'Twijfel', 'Bot twijfelde, klant koos zelf:' ),
			'escalated' => array( 'Naar medewerker', 'Klant vroeg om een medewerker.' ),
		);
		self::notice();
		?>
		<div class="wrap wpslc-wrap">
			<h1>Leerlijst</h1>
			<p class="wpslc-intro">Hier komen alle vragen die de bot niet (goed) kon beantwoorden. Werk ze af en de bot wordt elke keer slimmer.
				<br><strong>Koppel</strong> = het antwoord bestaat al, de bot kende alleen de woorden van de klant nog niet. <strong>Nieuwe FAQ</strong> = er is nog geen antwoord.</p>
			<ul class="subsubsub">
				<?php foreach ( array( 'new' => 'Te doen', 'done' => 'Afgehandeld', 'ignored' => 'Genegeerd' ) as $k => $label ) : ?>
					<li><a class="<?php echo $k === $status ? 'current' : ''; ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=wpslc-learn&status=' . $k ) ); ?>"><?php echo esc_html( $label ); ?></a><?php echo 'ignored' !== $k ? ' |' : ''; ?></li>
				<?php endforeach; ?>
			</ul>
			<br class="clear">

			<?php if ( ! $items ) : ?>
				<div class="wpslc-done-state"><?php echo 'new' === $status ? '🎉 Niets te doen: de bot kon alle recente vragen zelf beantwoorden.' : 'Geen items.'; ?></div>
			<?php else : ?>
			<table class="widefat striped wpslc-learn">
				<thead><tr><th style="width:34%">Vraag van de klant</th><th style="width:6%">Aantal</th><th>Actie</th></tr></thead>
				<tbody>
				<?php foreach ( array_slice( $items, 0, 150 ) as $it ) : ?>
					<?php $k = $kinds[ $it['kind'] ] ?? array( $it['kind'], '' ); ?>
					<tr>
						<td>
							<span class="wpslc-tag wpslc-tag-<?php echo esc_attr( $it['kind'] ); ?>"><?php echo esc_html( $k[0] ); ?></span>
							<div class="wpslc-learn-q">“<?php echo esc_html( $it['text'] ); ?>”</div>
							<div class="wpslc-sub">
								<?php echo esc_html( $k[1] ); ?>
								<?php if ( $it['faq_question'] && in_array( $it['kind'], array( 'unhelpful', 'picked' ), true ) ) : ?>
									<em><?php echo esc_html( $it['faq_question'] ); ?></em>
								<?php endif; ?>
								<?php if ( $it['conv_id'] ) : ?>
									· <a href="<?php echo esc_url( admin_url( 'admin.php?page=wpslc-chat&conv=' . (int) $it['conv_id'] ) ); ?>">gesprek bekijken</a>
								<?php endif; ?>
								· <?php echo esc_html( mysql2date( 'j M H:i', $it['last_at'] ) ); ?>
							</div>
						</td>
						<td><strong><?php echo (int) $it['count']; ?>×</strong></td>
						<td>
							<?php if ( 'new' === $status ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wpslc-attach">
								<?php wp_nonce_field( 'wpslc_learn_attach' ); ?>
								<input type="hidden" name="action" value="wpslc_learn_attach">
								<input type="hidden" name="learn_id" value="<?php echo (int) $it['id']; ?>">
								<select name="faq_id" class="wpslc-faq-select" data-text="<?php echo esc_attr( $it['text'] ); ?>" required>
									<option value="">— Koppel aan bestaande vraag —</option>
									<?php foreach ( $faqs as $f ) : ?>
										<option value="<?php echo (int) $f['id']; ?>" <?php selected( 'picked' === $it['kind'] && (int) $it['faq_id'] === (int) $f['id'] ); ?>><?php echo esc_html( $f['question'] ); ?></option>
									<?php endforeach; ?>
								</select>
								<input type="text" name="triggers" value="<?php echo esc_attr( implode( ', ', WPSLC_Store::suggest_triggers( $it['text'] ) ) ); ?>" placeholder="triggerwoorden, komma gescheiden" title="Deze woorden worden toegevoegd als triggerwoorden">
								<button class="button button-primary">Koppel</button>
							</form>
							<div class="wpslc-row-actions">
								<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=wpslc-faq&action=new&learn=' . (int) $it['id'] ) ); ?>">+ Nieuwe FAQ</a>
								<?php self::status_button( $it['id'], 'ignored', 'Negeren' ); ?>
							</div>
							<?php else : ?>
								<?php self::status_button( $it['id'], 'new', 'Terug naar te doen' ); ?>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function status_button( $id, $status, $label ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
			<?php wp_nonce_field( 'wpslc_learn_status' ); ?>
			<input type="hidden" name="action" value="wpslc_learn_status">
			<input type="hidden" name="learn_id" value="<?php echo (int) $id; ?>">
			<input type="hidden" name="status" value="<?php echo esc_attr( $status ); ?>">
			<button class="button-link"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/* ------------------------------------------------------------------ *
	 * Pagina: Bot-kennis (FAQ)
	 * ------------------------------------------------------------------ */

	public static function page_faq() {
		// phpcs:disable WordPress.Security.NonceVerification
		$action = isset( $_GET['action'] ) ? sanitize_key( $_GET['action'] ) : '';
		if ( 'edit' === $action || 'new' === $action ) {
			self::faq_form( isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0, isset( $_GET['learn'] ) ? absint( $_GET['learn'] ) : 0 );
			return;
		}
		// phpcs:enable
		$faqs = WPSLC_Store::get_faqs( false );
		self::notice();
		?>
		<div class="wrap wpslc-wrap">
			<h1 class="wp-heading-inline">Bot-kennis (FAQ)</h1>
			<a class="page-title-action" href="<?php echo esc_url( admin_url( 'admin.php?page=wpslc-faq&action=new' ) ); ?>">Nieuwe vraag</a>
			<hr class="wp-header-end">

			<div class="wpslc-tester">
				<h2>Test de bot</h2>
				<p>Typ een vraag zoals een klant hem zou stellen en zie welk antwoord de bot kiest.</p>
				<input type="text" id="wpslc-test-input" class="regular-text" placeholder="bijv. wanneer komt mijn pakket?">
				<div id="wpslc-test-out"></div>
			</div>

			<table class="widefat striped wpslc-faqs">
				<thead><tr><th>Vraag</th><th>Triggerwoorden</th><th style="width:70px">Gebruikt</th><th style="width:150px"></th></tr></thead>
				<tbody>
				<?php foreach ( $faqs as $f ) : ?>
					<tr class="<?php echo $f['active'] ? '' : 'wpslc-inactive'; ?>">
						<td>
							<strong><a href="<?php echo esc_url( admin_url( 'admin.php?page=wpslc-faq&action=edit&id=' . (int) $f['id'] ) ); ?>"><?php echo esc_html( $f['question'] ); ?></a></strong>
							<div class="wpslc-sub"><?php echo esc_html( $f['category'] ); ?><?php echo 'learned' === $f['source'] ? ' · <span class="wpslc-tag wpslc-tag-learned">geleerd</span>' : ''; // phpcs:ignore WordPress.Security.EscapeOutput ?><?php echo $f['active'] ? '' : ' · <em>uitgeschakeld</em>'; ?></div>
						</td>
						<td class="wpslc-trig"><?php echo esc_html( $f['triggers'] ); ?></td>
						<td><?php echo (int) $f['hits']; ?>×</td>
						<td>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=wpslc-faq&action=edit&id=' . (int) $f['id'] ) ); ?>">Bewerken</a> ·
							<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wpslc_toggle_faq&id=' . (int) $f['id'] ), 'wpslc_toggle_faq' ) ); ?>"><?php echo $f['active'] ? 'Uitzetten' : 'Aanzetten'; ?></a> ·
							<a class="wpslc-danger" onclick="return confirm('Deze vraag definitief verwijderen?');" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wpslc_delete_faq&id=' . (int) $f['id'] ), 'wpslc_delete_faq' ) ); ?>">Verwijderen</a>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<div class="wpslc-io">
				<div>
					<h2>Importeren</h2>
					<p>JSON (zelfde formaat als de export) of CSV met kolommen <code>vraag;antwoord;triggers;categorie;link</code> (triggers gescheiden met <code>|</code>). Bestaande vragen met dezelfde tekst worden bijgewerkt.</p>
					<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'wpslc_import' ); ?>
						<input type="hidden" name="action" value="wpslc_import">
						<input type="file" name="file" accept=".json,.csv,.txt" required>
						<button class="button">Importeren</button>
					</form>
				</div>
				<div>
					<h2>Exporteren / herstellen</h2>
					<p><a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wpslc_export' ), 'wpslc_export' ) ); ?>">Download alle FAQ's (JSON)</a></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('De 213 standaardvragen opnieuw inladen? Je eigen toevoegingen blijven staan; gewijzigde standaardvragen worden teruggezet.');">
						<?php wp_nonce_field( 'wpslc_reimport_start' ); ?>
						<input type="hidden" name="action" value="wpslc_reimport_start">
						<button class="button-link">Standaard-FAQ's opnieuw inladen</button>
					</form>
				</div>
			</div>
		</div>
		<?php
	}

	private static function faq_form( $id, $learn_id ) {
		$f = $id ? WPSLC_Store::get_faq( $id ) : null;
		if ( ! $f ) {
			$f = array(
				'question' => '',
				'answer'   => '',
				'triggers' => '',
				'category' => '',
				'link'     => '',
				'action'   => '',
				'active'   => 1,
			);
			if ( $learn_id && ( $l = WPSLC_Store::learn_get( $learn_id ) ) ) { // phpcs:ignore
				$f['question'] = $l['text'];
				$f['triggers'] = implode( ', ', WPSLC_Store::suggest_triggers( $l['text'] ) );
			}
		}
		?>
		<div class="wrap wpslc-wrap">
			<h1><?php echo $id ? 'Vraag bewerken' : 'Nieuwe vraag'; ?></h1>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wpslc-form">
				<?php wp_nonce_field( 'wpslc_save_faq' ); ?>
				<input type="hidden" name="action" value="wpslc_save_faq">
				<input type="hidden" name="id" value="<?php echo (int) $id; ?>">
				<input type="hidden" name="learn_id" value="<?php echo (int) $learn_id; ?>">
				<table class="form-table">
					<tr><th><label for="q">Vraag</label></th>
						<td><input id="q" name="question" class="large-text" required value="<?php echo esc_attr( $f['question'] ); ?>">
						<p class="description">Zoals de klant hem stelt. Wordt ook als suggestieknop getoond.</p></td></tr>
					<tr><th><label for="a">Antwoord</label></th>
						<td><textarea id="a" name="answer" rows="7" class="large-text" required><?php echo esc_textarea( $f['answer'] ); ?></textarea>
						<p class="description">Kort en concreet. Links en e-mailadressen worden in de chat automatisch klikbaar.</p></td></tr>
					<tr><th><label for="t">Triggerwoorden</label></th>
						<td><textarea id="t" name="triggers" rows="3" class="large-text"><?php echo esc_textarea( $f['triggers'] ); ?></textarea>
						<p class="description">Komma gescheiden. Losse woorden (<code>retour</code>) of korte zinnen (<code>geld terug</code>). Meervoud, hoofdletters, accenten en kleine typfouten herkent de bot zelf.</p></td></tr>
					<tr><th><label for="c">Categorie</label></th>
						<td><input id="c" name="category" class="regular-text" value="<?php echo esc_attr( $f['category'] ); ?>"></td></tr>
					<tr><th><label for="l">"Lees meer"-link</label></th>
						<td><input id="l" name="link" type="url" class="large-text" value="<?php echo esc_attr( $f['link'] ); ?>" placeholder="https://…"></td></tr>
					<tr><th><label for="ac">Na het antwoord</label></th>
						<td><select id="ac" name="faq_action">
							<option value="" <?php selected( $f['action'], '' ); ?>>Niets extra</option>
							<option value="contact" <?php selected( $f['action'], 'contact' ); ?>>Meteen contactformulier tonen (e-mail of telefoon)</option>
						</select>
						<p class="description">Handig bij vragen over prijzen, offertes of afspraken: de klant laat direct zijn gegevens achter en u krijgt een melding.</p></td></tr>
					<tr><th>Actief</th>
						<td><label><input type="checkbox" name="active" value="1" <?php checked( (int) $f['active'], 1 ); ?>> De bot mag deze vraag gebruiken</label></td></tr>
				</table>
				<p><button class="button button-primary">Opslaan</button>
					<a class="button-link" href="<?php echo esc_url( admin_url( 'admin.php?page=' . ( $learn_id ? 'wpslc-learn' : 'wpslc-faq' ) ) ); ?>">Annuleren</a></p>
			</form>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ *
	 * Pagina: Instellingen
	 * ------------------------------------------------------------------ */

	public static function page_settings() {
		$s = WPSLC_Store::settings();
		self::notice();
		$row = function ( $key, $label, $type = 'text', $desc = '' ) use ( $s ) {
			echo '<tr><th><label for="wpslc-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td>';
			if ( 'textarea' === $type ) {
				echo '<textarea id="wpslc-' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '" rows="3" class="large-text">' . esc_textarea( $s[ $key ] ) . '</textarea>';
			} elseif ( 'checkbox' === $type ) {
				echo '<label><input type="checkbox" id="wpslc-' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '" value="1" ' . checked( (int) $s[ $key ], 1, false ) . '> ' . esc_html( $desc ) . '</label>';
				$desc = '';
			} else {
				echo '<input id="wpslc-' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '" type="' . esc_attr( $type ) . '" class="regular-text" value="' . esc_attr( $s[ $key ] ) . '"' . ( 'number' === $type ? ' step="0.1"' : '' ) . '>';
			}
			if ( $desc ) {
				echo '<p class="description">' . esc_html( $desc ) . '</p>';
			}
			echo '</td></tr>';
		};
		?>
		<div class="wrap wpslc-wrap">
			<h1>Instellingen live chat</h1>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'wpslc_save_settings' ); ?>
				<input type="hidden" name="action" value="wpslc_save_settings">
				<table class="form-table">
					<?php
					$row( 'enabled', 'Chat aan', 'checkbox', 'Toon de chat op de website' );
					$row( 'hide_on_checkout', 'Afrekenpagina', 'checkbox', 'Verberg de chat op de checkout' );
					$row( 'notify_email', 'Meldingen naar', 'email', 'Hier komt een e-mail binnen als een klant een medewerker wil spreken. Wordt niet aan klanten getoond.' );
					$row( 'contact_email', 'Publiek e-mailadres', 'email', 'Dit adres zien klanten in antwoorden ({contact_email}) en als antwoordadres. Standaard het afzenderadres van WooCommerce of het beheerdersadres; pas het aan als dat geen publiek adres is.' );
					$row( 'formal', 'Aanspreekvorm', 'checkbox', 'Spreek bezoekers aan met "u" in plaats van "je" (vaste teksten van de chat en de e-mail aan de klant)' );
					$row( 'bot_name', 'Naam in de chat', 'text', 'Ook gebruikt voor {shop_name} in FAQ-antwoorden.' );
					$row( 'welcome', 'Welkomstbericht', 'textarea' );
					$row( 'online_text', 'Tekst als medewerker online is' );
					$row( 'offline_text', 'Tekst als niemand online is', 'text', 'Verschijnt nadat de klant zijn gegevens heeft achtergelaten. Noem hier uw reactietermijn, bijvoorbeeld: We nemen binnen 24 uur contact met u op.' );
					$row( 'color', 'Accentkleur', 'color' );
					$row( 'header_color', 'Kleur kopbalk', 'color' );
					$row( 'privacy_url', 'Privacy-pagina', 'url' );
					$row( 'popular', 'Snelknoppen (FAQ-id\'s)', 'text', 'Komma gescheiden id\'s van vragen die als knop verschijnen. Leeg = automatisch de meest gestelde.' );
					$row( 'threshold', 'Zekerheidsdrempel', 'number', 'Standaard 2.5. Hoger = bot antwoordt minder snel en vraagt vaker "bedoel je…". Lager = bot gokt sneller.' );
					$row( 'retention_days', 'Bewaartermijn (dagen)', 'number', 'Gesprekken en leeritems ouder dan dit worden automatisch verwijderd (AVG).' );
					?>
				</table>
				<p><button class="button button-primary">Opslaan</button></p>
			</form>
			<p class="description">Tip: elke link naar <code>#chat</code> of element met class <code>wpslc-open-chat</code> op de site opent de chat.</p>
		</div>
		<?php
	}

	private static function notice() {
		// phpcs:ignore WordPress.Security.NonceVerification
		$msg = isset( $_GET['wpslc_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['wpslc_msg'] ) ) : '';
		if ( $msg ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
		}
	}

	/* ------------------------------------------------------------------ *
	 * Formulier-handlers
	 * ------------------------------------------------------------------ */

	public static function handle_save_faq() {
		self::guard( 'save_faq' );
		$id       = absint( self::post( 'id', 0 ) );
		$learn_id = absint( self::post( 'learn_id', 0 ) );
		$new_id   = WPSLC_Store::save_faq(
			array(
				'question' => self::post( 'question' ),
				'answer'   => self::post( 'answer' ),
				'triggers' => self::post( 'triggers' ),
				'category' => self::post( 'category' ),
				'link'     => self::post( 'link' ),
				'action'   => self::post( 'faq_action' ),
				'active'   => '' !== self::post( 'active' ),
			),
			$id,
			$learn_id ? 'learned' : 'manual'
		);
		if ( $learn_id && $new_id ) {
			WPSLC_Store::learn_set_status( $learn_id, 'done' );
			self::back( 'wpslc-learn', array( 'wpslc_msg' => 'Nieuwe vraag toegevoegd aan de bot.' ) );
		}
		self::back( 'wpslc-faq', array( 'wpslc_msg' => $new_id ? 'Opgeslagen.' : 'Vraag en antwoord zijn verplicht.' ) );
	}

	public static function handle_delete_faq() {
		self::guard( 'delete_faq' );
		WPSLC_Store::delete_faq( absint( $_GET['id'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification
		self::back( 'wpslc-faq', array( 'wpslc_msg' => 'Verwijderd.' ) );
	}

	public static function handle_toggle_faq() {
		self::guard( 'toggle_faq' );
		$f = WPSLC_Store::get_faq( absint( $_GET['id'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( $f ) {
			$f['active'] = ! (int) $f['active'];
			WPSLC_Store::save_faq( $f, (int) $f['id'] );
		}
		self::back( 'wpslc-faq' );
	}

	public static function handle_import() {
		self::guard( 'import' );
		$n = 0;
		if ( ! empty( $_FILES['file']['tmp_name'] ) && is_uploaded_file( $_FILES['file']['tmp_name'] ) && $_FILES['file']['size'] < 2 * MB_IN_BYTES ) { // phpcs:ignore
			$n = WPSLC_Store::import_string( file_get_contents( $_FILES['file']['tmp_name'] ), 'import' ); // phpcs:ignore
		}
		self::back( 'wpslc-faq', array( 'wpslc_msg' => $n . ' vragen geïmporteerd.' ) );
	}

	public static function handle_reimport_start() {
		self::guard( 'reimport_start' );
		$n = WPSLC_Store::import_file( WPSLC_DIR . 'data/faq-start.json', 'import' );
		self::back( 'wpslc-faq', array( 'wpslc_msg' => $n . ' standaardvragen ingeladen.' ) );
	}

	public static function handle_export() {
		self::guard( 'export' );
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="chat-faq-' . gmdate( 'Y-m-d' ) . '.json"' );
		echo wp_json_encode( WPSLC_Store::export_faqs(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		exit;
	}

	public static function handle_learn_attach() {
		self::guard( 'learn_attach' );
		$learn_id = absint( self::post( 'learn_id', 0 ) );
		$faq_id   = absint( self::post( 'faq_id', 0 ) );
		if ( $faq_id && WPSLC_Store::add_triggers( $faq_id, self::post( 'triggers' ) ) ) {
			WPSLC_Store::learn_set_status( $learn_id, 'done' );
			self::back( 'wpslc-learn', array( 'wpslc_msg' => 'Triggerwoorden toegevoegd. De bot herkent deze vraag nu.' ) );
		}
		self::back( 'wpslc-learn', array( 'wpslc_msg' => 'Kies een bestaande vraag om aan te koppelen.' ) );
	}

	public static function handle_learn_status() {
		self::guard( 'learn_status' );
		$status = self::post( 'status' );
		if ( in_array( $status, array( 'new', 'done', 'ignored' ), true ) ) {
			WPSLC_Store::learn_set_status( absint( self::post( 'learn_id', 0 ) ), $status );
		}
		self::back( 'wpslc-learn' );
	}

	public static function handle_save_settings() {
		self::guard( 'save_settings' );
		WPSLC_Store::save_settings( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security
		self::back( 'wpslc-settings', array( 'wpslc_msg' => 'Instellingen opgeslagen.' ) );
	}
}
