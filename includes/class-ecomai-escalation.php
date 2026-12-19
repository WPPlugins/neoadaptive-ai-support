<?php
/**
 * Escalation handler class.
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ECOMAI_Escalation
 *
 * Manages escalation triggers and notifications.
 */
class ECOMAI_Escalation {

	/**
	 * Returns true when the admin explicitly disabled escalation site-wide.
	 *
	 * @return bool
	 */
	public function is_master_disabled() {
		return ! get_option( 'ecomai_escalation_enabled', 1 );
	}

	/**
	 * Whether no person can be reached at all, so the assistant must not promise a hand-over:
	 * the shop's own switch. An administrator can always take a conversation over from the
	 * Conversations page.
	 *
	 * @return bool
	 */
	public function is_globally_disabled() {
		return $this->is_master_disabled();
	}

	/**
	 * Determines whether a message/conversation should be escalated.
	 *
	 * @param string $message    User message.
	 * @param int    $turn_count Number of turns in conversation so far.
	 * @return bool
	 */
	public function should_escalate( $message, $turn_count, $session_id = '' ) {
		// Only the shop's own switch stops a hand-over: the request is put in the queue by
		// handle_submit_contact_form() and waits there until someone takes it.
		if ( $this->is_master_disabled() ) {
			return false;
		}

		if ( $this->has_trigger_signal( $message ) ) {
			return true;
		}

		// Escalate after configurable max turns (minimum 5 to prevent accidental triggers).
		$max_turns = absint( get_option( 'ecomai_max_turns', 50 ) );
		if ( $max_turns < 5 ) {
			$max_turns = 50;
		}
		if ( $turn_count >= $max_turns ) {
			return true;
		}

		// Sentiment-based escalation: auto-escalate when conversation sentiment is "frustrated".
		// The stored mood was read before this message, so the mood is read here with the message:
		// the customer who just lost patience is handed over now, not one message later, and one
		// who has just thanked for a solution is not.
		if ( $session_id && get_option( 'ecomai_escalate_on_frustrated', 0 ) ) {
			$history   = ECOMAI()->conversation->get_history( $session_id );
			$history[] = array( 'role' => 'user', 'content' => (string) $message );
			if ( 'frustrated' === ECOMAI_Sentiment::read( ECOMAI_Sentiment::customer_texts( $history ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Handles an escalation event — sends notifications and returns a message.
	 *
	 * @param string $session_id Session ID.
	 * @param string $message    Triggering user message.
	 * @param array  $history    Full conversation history.
	 * @return string Response message to send to the user.
	 */
	public function handle( $session_id, $message, $history ) {
		// The team is alerted after the contact form is sent (handle_submit_contact_form() in
		// ECOMAI_Core), so the alert carries the customer's details.

		return sprintf(
			/* translators: %s: support email address. */
			__(
				"I understand you'd like to speak with a human agent. I've notified our support team and they'll be in touch with you shortly via email.\n\nIn the meantime, you can also reach us at: %s\n\nThank you for your patience!",
				'neoadaptive-ai-support'
			),
			// The address set for support requests; the administrator's own account address is not handed to visitors.
			sanitize_email( (string) get_option( 'ecomai_escalation_email', '' ) ) ?: __( 'our contact page', 'neoadaptive-ai-support' )
		);
	}

	/**
	 * Sends an escalation notification email with customer contact information.
	 *
	 * @param string $to       Recipient email.
	 * @param string $session_id Session ID.
	 * @param array  $history    Conversation history.
	 * @param string $name      Customer name.
	 * @param string $email     Customer email.
	 * @param string $phone     Customer phone number.
	 * @param array  $details   need, order_ref (from the hand-over form).
	 * @return bool
	 */
	public function send_email_with_contact( $to, $session_id, $history, $name, $email, $phone, $details = array() ) {
		return $this->send_team_alert(
			$to,
			$session_id,
			$history,
			array(
				'name'  => (string) $name,
				'email' => (string) $email,
				'phone' => (string) $phone,
			),
			(array) $details
		);
	}

	/**
	 * The team's alert e-mail, written in the site's language whoever triggered it (a visitor
	 * browsing in another language, an administrator with another admin language). What the
	 * customer wrote is quoted as it is.
	 *
	 * @param string     $to         Recipient.
	 * @param string     $session_id Session ID.
	 * @param array      $history    Conversation messages.
	 * @param array      $contact    name, email, phone.
	 * @param array      $details    need, order_ref.
	 * @return bool
	 */
	private function send_team_alert( $to, $session_id, $history, $contact, $details ) {
		return ECOMAI_Core::in_team_language(
			function () use ( $to, $session_id, $history, $contact, $details ) {
				$site    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
				$heading = __( 'A customer asked to speak to a person', 'neoadaptive-ai-support' );
				$subject = '[' . $site . '] ' . $heading . ( ! empty( $contact['name'] ) ? ' – ' . $contact['name'] : '' );
				$link    = admin_url( 'admin.php?page=ecomai-conversations&search=' . rawurlencode( (string) $session_id ) );

				$body  = '<html><body>';
				$body .= '<h2 style="color:#6366f1;">' . esc_html( $heading ) . '</h2>';
				$body .= '<p>' . esc_html__( 'Their details and the conversation are below. You can answer them from the Conversations page of the plugin.', 'neoadaptive-ai-support' ) . '</p>';

				if ( is_array( $contact ) ) {
					$body .= '<div style="background:#fef3c7;padding:16px;border-radius:8px;border-left:4px solid #f59e0b;margin-bottom:20px;">';
					$body .= '<h3 style="margin-top:0;color:#92400e;">' . esc_html__( 'Customer Information', 'neoadaptive-ai-support' ) . '</h3>';
					$body .= '<p><strong>' . esc_html__( 'Name:', 'neoadaptive-ai-support' ) . '</strong> ' . esc_html( $contact['name'] ) . '</p>';
					$body .= '<p><strong>' . esc_html__( 'Email:', 'neoadaptive-ai-support' ) . '</strong> <a href="mailto:' . esc_attr( $contact['email'] ) . '">' . esc_html( $contact['email'] ) . '</a></p>';
					if ( '' !== $contact['phone'] ) {
						$body .= '<p><strong>' . esc_html__( 'Phone:', 'neoadaptive-ai-support' ) . '</strong> ' . esc_html( $contact['phone'] ) . '</p>';
					}
					// What they asked for and the order concerned, from the handoff form.
					if ( ! empty( $details['order_ref'] ) ) {
						/* translators: %s: order number typed by the customer. */
						$body .= '<p>' . esc_html( sprintf( __( 'Order number: %s', 'neoadaptive-ai-support' ), $details['order_ref'] ) ) . '</p>';
					}
					if ( ! empty( $details['need'] ) ) {
						/* translators: %s: what the customer wrote in the "what do you need" field. */
						$body .= '<p>' . nl2br( esc_html( sprintf( __( 'Request for the team: %s', 'neoadaptive-ai-support' ), $details['need'] ) ) ) . '</p>';
					}
					$body .= '</div>';
				}

				$body .= '<p><strong>' . esc_html__( 'Site:', 'neoadaptive-ai-support' ) . '</strong> ' . esc_html( $site ) . '</p>';
				$body .= '<p><strong>' . esc_html__( 'Session ID:', 'neoadaptive-ai-support' ) . '</strong> ' . esc_html( $session_id ) . '</p>';
				$body .= '<p><strong>' . esc_html__( 'Time:', 'neoadaptive-ai-support' ) . '</strong> ' . esc_html( current_time( 'Y-m-d H:i:s' ) ) . '</p>';
				$body .= '<p><a href="' . esc_url( $link ) . '" style="display:inline-block;padding:10px 20px;background:#6366f1;color:#fff;text-decoration:none;border-radius:6px;font-weight:600;">' . esc_html__( 'Open Conversation', 'neoadaptive-ai-support' ) . '</a></p>';
				$body .= '<hr>';
				$body .= '<h3>' . esc_html__( 'Conversation transcript', 'neoadaptive-ai-support' ) . '</h3>';
				$body .= '<div style="background:#f9fafb;padding:16px;border-radius:8px;font-family:monospace;">';

				$labels = array(
					'user'      => __( 'Customer', 'neoadaptive-ai-support' ),
					'assistant' => __( 'Assistant', 'neoadaptive-ai-support' ),
					'human'     => __( 'Agent', 'neoadaptive-ai-support' ),
				);
				foreach ( (array) $history as $msg ) {
					if ( ! is_array( $msg ) ) {
						continue;
					}
					$role  = (string) ( $msg['role'] ?? '' );
					$label = isset( $labels[ $role ] ) ? $labels[ $role ] : ucfirst( $role );
					$color = 'user' === $role ? '#1f2937' : '#6366f1';
					// The messages are quoted as they were written.
					$body .= '<p><strong style="color:' . $color . ';">' . esc_html( $label ) . ':</strong> ' . esc_html( (string) ( $msg['content'] ?? '' ) ) . '</p>';
				}

				$body .= '</div>';
				$body .= '</body></html>';

				return wp_mail( $to, $subject, $body, array( 'Content-Type: text/html; charset=UTF-8' ) );
			}
		);
	}

	/**
	 * Whether a message asks for a person: an agent, an adviser, a call back, a phone number.
	 * Built in for English, French, Spanish, German, Italian, Portuguese and Dutch, on top of
	 * the shop's own keyword list, so a shop does not depend on English words. Accents are
	 * optional (both spellings are listed).
	 *
	 * @param string $message Customer message (any case).
	 * @return bool
	 */
	public function is_human_request( $message ) {
		$text = function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $message ) : strtolower( (string) $message );
		if ( '' === trim( $text ) ) {
			return false;
		}
		$phrases = array(
			// English.
			'speak to a', 'speak with a', 'talk to a', 'talk with a', 'real person', 'human being', 'a human', 'live agent', 'an agent', 'call me', 'call back', 'callback', 'phone number', 'contact support', 'customer service',
			// French.
			'parler à un', 'parler a un', 'parler à quelqu', 'parler a quelqu', 'un conseiller', 'une conseillère', 'un humain', 'vraie personne', 'un agent', 'interlocuteur', 'être rappel', 'etre rappel', 'me rappeler', 'rappelez-moi', 'rappelez moi', 'rappel téléphonique', 'demande d\'appel', 'demande d’appel', 'numéro de téléphone', 'numero de telephone', 'par téléphone', 'par telephone', 'vous joindre', 'vous appeler', 'joindre quelqu', 'contacter le support', 'contacter le service', 'service client', 'prise de contrôle par un agent',
			// Spanish.
			'hablar con un', 'hablar con una', 'hablar con alguien', 'persona real', 'un humano', 'un ser humano', 'un agente', 'un asesor', 'una asesora',
			'atención al cliente', 'atencion al cliente', 'servicio al cliente', 'llámame', 'llamame', 'llámenme', 'llamenme', 'que me llamen', 'número de teléfono', 'numero de telefono',
			// German (ü also written ue).
			'mit einem mitarbeiter', 'mit einer mitarbeiterin', 'mit jemandem sprechen', 'mit jemandem reden', 'einen menschen', 'einem menschen', 'echte person', 'echten person', 'einen berater', 'einer beraterin',
			'rückruf', 'rueckruf', 'zurückrufen', 'zurueckrufen', 'ruft mich an', 'rufen sie mich an', 'kundenservice', 'kundendienst', 'telefonnummer', 'support kontaktieren',
			// Italian.
			'parlare con un', 'parlare con una', 'parlare con qualcuno', 'persona vera', 'persona reale', 'un essere umano', 'un umano', 'un operatore', 'un\'operatrice', 'un consulente',
			'richiamatemi', 'richiamami', 'mi richiami', 'servizio clienti', 'assistenza clienti', 'numero di telefono',
			// Portuguese (Brazil and Portugal).
			'falar com um', 'falar com uma', 'falar com alguém', 'falar com alguem', 'pessoa real', 'um humano', 'um ser humano', 'um atendente', 'uma atendente', 'um agente', 'um consultor',
			'atendimento humano', 'atendimento ao cliente', 'serviço ao cliente', 'servico ao cliente', 'suporte humano', 'me ligue', 'me liguem', 'ligue para mim', 'ligar para mim', 'número de telefone', 'numero de telefone',
			// Dutch.
			'spreken met een', 'praten met een', 'met iemand spreken', 'met iemand praten', 'iemand spreken', 'echt persoon', 'echte persoon', 'een mens', 'een medewerker', 'een adviseur',
			'klantenservice', 'klantendienst', 'bel me', 'bel mij', 'terugbellen', 'teruggebeld', 'telefoonnummer',
		);
		/**
		 * The built-in phrases that count as asking for a person.
		 *
		 * @param string[] $phrases Lower-case phrases.
		 */
		$phrases = (array) apply_filters( 'ecomai_human_request_phrases', $phrases );
		$text = str_replace( '’', "'", $text );
		foreach ( $phrases as $phrase ) {
			$phrase = (string) $phrase;
			if ( '' === $phrase || false === strpos( $text, $phrase ) ) {
				continue;
			}
			// The phrase must start a word: "bel me" is not in "label me", "een mens" not in "geen mens".
			if ( preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $phrase, '/' ) . '/u', $text ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What a customer who is waiting for a person is told: that the request was passed on.
	 *
	 * @param bool $offer_help Add that the assistant can keep helping meanwhile.
	 * @return string Plain text.
	 */
	public function waiting_message( $offer_help = true ) {
		$text = __( 'Your request and this conversation have been sent to our team. They will answer as soon as they can, here or by e-mail.', 'neoadaptive-ai-support' );
		if ( $offer_help ) {
			$text .= "\n\n" . __( 'In the meantime I can keep helping: just write your question.', 'neoadaptive-ai-support' );
		}
		/**
		 * Filters the message shown to a customer who is waiting for a person.
		 *
		 * @param string $text Message.
		 */
		return (string) apply_filters( 'ecomai_escalation_waiting_message', $text );
	}

	/**
	 * Returns configured escalation trigger keywords.
	 *
	 * @return array
	 */
	public function get_trigger_keywords() {
		$keywords = $this->stored_trigger_keywords();
		// The plugin's default list (never changed by the shop) also counts in the site's language.
		$default = array_map( 'strtolower', ECOMAI_Core::DEFAULT_ESCALATION_KEYWORDS );
		if ( array_map( 'strtolower', $keywords ) === $default ) {
			/* translators: escalation keywords: a message containing one of these words or phrases is handed to a person. Comma-separated, lower case; translate each one (keep short, common phrases). */
			$translated = __( 'human, agent, talk to someone, speak to, call me, urgent, emergency, problem with, issue with', 'neoadaptive-ai-support' );
			foreach ( explode( ',', $translated ) as $word ) {
				$word = sanitize_text_field( trim( $word ) );
				if ( '' !== $word && ! in_array( $word, $keywords, true ) ) {
					$keywords[] = $word;
				}
			}
		}
		return $keywords;
	}

	/**
	 * Escalation keywords as saved by the shop (the built-in list when none are saved).
	 *
	 * @return array
	 */
	private function stored_trigger_keywords() {
		$stored = get_option( 'ecomai_escalation_keywords', '' );

		if ( empty( $stored ) ) {
			return array( 'human', 'agent', 'talk to someone', 'speak to', 'call me', 'urgent', 'emergency', 'problem with', 'issue with', 'supervisor', 'manager', 'representative', 'person' );
		}

		if ( is_array( $stored ) ) {
			// Filter out empty strings — strpos($msg, '') always returns 0 (truthy), causing false triggers.
			return array_values( array_filter( array_map( 'sanitize_text_field', $stored ) ) );
		}

		$stored  = (string) $stored;
		$decoded = json_decode( $stored, true );
		if ( is_array( $decoded ) ) {
			// Filter out empty strings — strpos($msg, '') always returns 0 (truthy), causing false triggers.
			return array_values( array_filter( array_map( 'sanitize_text_field', $decoded ) ) );
		}

		// Plain text fallback. Accept both legacy comma-separated strings
		// and newline-separated textarea values so sites with older
		// option storage still match the same way the admin UI saves.
		return array_values( array_filter( array_map( 'sanitize_text_field', array_map( 'trim', preg_split( '/[\r\n,]+/', $stored ) ) ) ) );
	}

	/**
	 * Returns true when a customer message explicitly asks for human support
	 * or contains a configured escalation keyword/frustration signal.
	 *
	 * This intentionally does not include max-turn or sentiment escalation:
	 * callers use it before AI processing so that a direct "urgent / agent /
	 * speak to someone" request is always handed over.
	 *
	 * @param string $message Customer message.
	 * @return bool
	 */
	public function has_trigger_signal( $message ) {
		if ( ! is_string( $message ) || '' === trim( $message ) ) {
			return false;
		}

		$message_lower = function_exists( 'mb_strtolower' ) ? mb_strtolower( $message ) : strtolower( $message );

		// A request for a person, in the languages shops use.
		if ( $this->is_human_request( $message_lower ) ) {
			return true;
		}

		foreach ( $this->get_trigger_keywords() as $keyword ) {
			$keyword = function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $keyword ) : strtolower( (string) $keyword );
			if ( '' !== $keyword && strpos( $message_lower, $keyword ) !== false ) {
				return true;
			}
		}

		$frustration_signals = array( 'useless', 'stupid', 'terrible', 'awful', 'not working', 'frustrated', 'angry', 'ridiculous', 'waste of time', 'speak to', 'talk to', 'human', 'agent', 'supervisor' );
		foreach ( $frustration_signals as $signal ) {
			if ( strpos( $message_lower, $signal ) !== false ) {
				return true;
			}
		}

		return false;
	}

}
