<?php
/**
 * Mood of a conversation, read from what the customer wrote.
 *
 * No AI call: whole words and phrases in English, French, Spanish, German, Italian, Portuguese
 * and Dutch, written with or without accents. The answer is one of the four moods the Conversations screen, its
 * filters and the Dashboard already use: positive, neutral, negative, frustrated.
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ECOMAI_Sentiment
 */
class ECOMAI_Sentiment {

	/**
	 * The four moods, as stored in the conversations table.
	 */
	const MOODS = array( 'positive', 'neutral', 'negative', 'frustrated' );

	/**
	 * Regular expressions of each kind of signal, built once per request.
	 *
	 * @var array|null
	 */
	private static $compiled = null;

	/**
	 * Whether a stored customer message is marked as not typed by the customer.
	 *
	 * @param string $text Message text.
	 * @return bool
	 */
	private static function not_typed( $text ) {
		/**
		 * Filters whether a stored customer message was not typed by the customer. Such a
		 * message is not read for the mood.
		 *
		 * @param bool   $not_typed Default false.
		 * @param string $text      Message text.
		 */
		return (bool) apply_filters( 'ecomai_sentiment_not_typed', false, (string) $text );
	}

	/**
	 * The customer's own messages of a stored conversation, oldest first. Signals sent by the chat
	 * script ("__name__") and messages not typed by the customer are left out.
	 *
	 * @param array $messages Stored messages ({role, content}).
	 * @return string[]
	 */
	public static function customer_texts( $messages ) {
		$texts = array();
		foreach ( (array) $messages as $msg ) {
			if ( ! is_array( $msg ) || 'user' !== ( $msg['role'] ?? '' ) || ! isset( $msg['content'] ) || ! is_scalar( $msg['content'] ) ) {
				continue;
			}
			$text = trim( wp_strip_all_tags( (string) $msg['content'] ) );
			if ( '' === $text || preg_match( '/^__[a-z_]+__$/', $text ) || self::not_typed( $text ) ) {
				continue;
			}
			$texts[] = $text;
		}
		return $texts;
	}

	/**
	 * The mood a star rating gives: the customer's own verdict. 3 stars says nothing either way.
	 *
	 * @param int $rating 1 to 5 (0 = none).
	 * @return string A mood, or '' when the rating does not decide.
	 */
	public static function from_rating( $rating ) {
		$map = array(
			1 => 'frustrated',
			2 => 'negative',
			4 => 'positive',
			5 => 'positive',
		);
		return $map[ (int) $rating ] ?? '';
	}

	/**
	 * Reads the mood of a customer from what they wrote.
	 *
	 * - "frustrated": they had to insist, or say the service is failing them ("toujours pas reçu",
	 *   "inadmissible", "third time I ask", shouting).
	 * - "negative": displeasure ("déçu", "I want a refund", "kaputt und enttäuscht"), or several
	 *   problems told calmly.
	 * - "positive": praise or thanks for a solution, and nothing bad, or the latest message that
	 *   says anything is one of praise (the conversation ended well).
	 * - "neutral": otherwise. Plain "merci" or "cordialement" is politeness, not praise.
	 *
	 * The mood follows the conversation: when the latest message that says something is angry,
	 * the conversation is angry, whatever was said before.
	 *
	 * @param string[] $texts The customer's messages, oldest first.
	 * @return string 'frustrated', 'negative', 'positive' or 'neutral'.
	 */
	public static function read( $texts ) {
		$texts = array_values( array_filter( array_map( 'strval', (array) $texts ), 'strlen' ) );
		if ( ! $texts ) {
			return 'neutral';
		}
		$re    = self::compiled();
		$total = array( 'frustrated' => 0.0, 'negative' => 0.0, 'trouble' => 0.0, 'positive' => 0.0 );
		$last  = null; // Signals of the latest message that has any.

		foreach ( $texts as $raw ) {
			if ( self::not_typed( $raw ) ) {
				continue;
			}
			$text = self::fold( $raw );
			$hits = array_fill_keys( array_keys( $total ), 0.0 );

			// "pas de souci", "no problem", "kein Problem": politeness, not a problem.
			$text = (string) preg_replace( $re['neutral'], ' ', $text );

			// Praise, unless negated ("pas super", "not great", "nicht zufrieden").
			$hits['positive'] = (float) preg_match_all( $re['positive'], (string) preg_replace( $re['negated'], ' ', $text ) );
			// "Problème résolu" is not also a problem.
			$text = (string) preg_replace( $re['resolved'], ' ', $text );
			foreach ( array( 'frustrated', 'negative', 'trouble' ) as $kind ) {
				$hits[ $kind ] = (float) preg_match_all( $re[ $kind ], $text );
			}

			// Shouting: several exclamation marks, a message mostly in capitals ("MERCI !!" is not).
			if ( 0.0 === $hits['positive'] ) {
				if ( preg_match( '/!{2,}|\?!|!\?/', $raw ) ) {
					$hits['frustrated'] += 0.5;
				}
				$letters = (int) preg_match_all( '/\p{L}/u', $raw );
				if ( $letters >= 12 && (int) preg_match_all( '/\p{Lu}/u', $raw ) / $letters >= 0.6 ) {
					$hits['frustrated'] += 0.5;
				}
			}

			foreach ( $hits as $kind => $n ) {
				$total[ $kind ] += $n;
			}
			if ( array_sum( $hits ) > 0 ) {
				$last = $hits;
			}
		}

		// It ended well: the latest message that says anything is praise, with nothing bad in it.
		if ( $last && $last['positive'] >= 1 && 0.0 === $last['frustrated'] + $last['negative'] + $last['trouble'] ) {
			return 'positive';
		}
		if ( $total['frustrated'] >= 1 ) {
			return 'frustrated';
		}
		$bad = $total['frustrated'] + $total['negative'] + 0.5 * $total['trouble'];
		if ( $total['negative'] >= 1 || $bad >= 1 ) {
			return 'negative';
		}
		if ( $total['positive'] >= 1 && 0.0 === $bad ) {
			return 'positive';
		}
		return 'neutral';
	}

	/**
	 * Lower case without accents, plain apostrophes, single spaces: customers often type
	 * "decu", "recu", "deja" or "enttauscht".
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function fold( $text ) {
		$text = function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $text, 'UTF-8' ) : strtolower( (string) $text );
		$text = strtr(
			$text,
			array(
				'à' => 'a', 'á' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'å' => 'a',
				'ç' => 'c', 'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
				'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ñ' => 'n',
				'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o',
				'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y',
				'œ' => 'oe', 'æ' => 'ae', 'ß' => 'ss',
				'’' => "'", '‘' => "'", '`' => "'", '´' => "'",
				"\xC2\xA0" => ' ', "\xE2\x80\xAF" => ' ',
			)
		);
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * Words and phrases of each kind of signal, written lower case and without accents (see fold()).
	 *
	 * @return array Kind => list of regular-expression fragments.
	 */
	public static function signals() {
		$signals = array(
			// Exasperation: the customer has had to insist, or says the service itself is failing them.
			'frustrated' => array(
				// English.
				'already told you', 'i (?:have )?already (?:said|told|sent|explained|asked)', 'how many (?:more )?times (?:do i|must i|have i|should i|will i)', 'waste of (?:my )?time',
				'still (?:waiting|nothing|no (?:answer|reply|response|news|refund|word)|not (?:received|arrived|delivered|working|fixed|resolved|refunded))',
				'(?:no ?one|nobody) (?:answers|replies|responds|is answering|gets back|picks up)', 'you never (?:answer|reply|respond)',
				'(?:the|a) (?:second|third|fourth|fifth|2nd|3rd|4th|5th) time', 'fed up', 'sick (?:and tired )?of', 'i give up',
				'ridiculous', 'unacceptable', 'outrageous', 'disgraceful', 'shameful', 'a joke', 'scam(?:s|med|mers?)?', 'rip[- ]?off', 'fraud',
				'useless', 'incompetent', 'pathetic', 'worst (?:service|company|shop|store|experience)', 'never (?:again|ordering again)', 'lawyer', 'chargeback',
				// French.
				"(?:je (?:vous )?(?:l'|les )?ai|j'ai) deja (?:dit|explique|envoye|ecrit|donne|repondu|demande|signale|appele|relance)", 'deja dit',
				'combien de fois (?:dois-je|devrai-je|faut-il que je|je dois|vais-je|je vous|vous)', '(?<!merci )encore une fois(?!,? merci)', 'je (?:vous )?(?:le )?repete',
				'toujours (?:pas|rien|aucune?|sans|en attente|le meme probleme)', "j'en ai marre", 'marre', 'ras[ -]le[ -]bol', 'perte de temps', "j'abandonne",
				'personne ne (?:me )?(?:repond|rappelle|decroche)', 'vous ne (?:me )?(?:repondez|rappelez) (?:jamais|pas|toujours pas|plus)',
				'(?:aucune|sans|pas de|jamais de) (?:reponse|nouvelles?)', '(?:deuxieme|troisieme|quatrieme|[2-5]e|[2-5]eme|[2-5]ieme) (?:message|mail|e-mail|relance)',
				"(?:deuxieme|troisieme|quatrieme|[2-5]e|[2-5]eme|[2-5]ieme) fois que je (?:vous )?(?:ecris|demande|relance|appelle|contacte|signale|reclame)",
				'inadmissible', 'inacceptable', 'scandale(?:ux|use)?', 'honteu(?:x|se)', 'une honte', 'arnaque(?:s|urs?)?', 'escroc(?:s|querie)?', 'voleurs?',
				'ridicule', 'vous vous moquez', 'se moquer du monde', "n'importe quoi", 'inutile', 'incompetente?s?', 'pitoyable', 'plus jamais',
				'porter plainte', 'mon avocat', 'mise en demeure', 'litige',
				// Spanish.
				'ya (?:se )?(?:lo )?(?:dije|he dicho|explique|envie|escribi)', 'cuantas veces (?:tengo que|mas|les? (?:he|tengo))', '(?:segunda|tercera|cuarta) vez que (?:les? )?(?:escribo|pregunto|llamo|reclamo)',
				'(?:todavia|aun) (?:no (?:he recibido|lo he recibido|ha llegado|me han (?:respondido|contestado|devuelto))|nada|sin (?:respuesta|noticias|recibir)|estoy esperando)', 'sigo esperando', 'sigue sin', 'nadie (?:me )?(?:responde|contesta)', 'nunca (?:responden|contestan)', '(?:sin|ninguna) respuesta',
				'estoy hart[oa]', 'perdida de tiempo', 'inaceptable', 'inadmisible', 'vergonzoso', '(?:una )?verguenza', 'estafa(?:dores)?', 'ridiculo', 'una broma',
				'inutil(?:es)?', 'incompetentes?', 'me rindo', 'nunca mas',
				// German.
				'(?:habe|hab) (?:ihnen |euch |es |das )?(?:doch )?schon (?:gesagt|geschrieben|erkla(?:e)?rt|geschickt)', 'schon (?:mehrfach|mehrmals|zigmal)', 'wie oft noch',
				'(?:schreibe|frage|melde) (?:ihnen |euch |mich )?(?:jetzt )?zum (?:zweiten|dritten|vierten) mal', 'zum (?:zweiten|dritten|vierten) mal (?:schreibe|frage|melde)',
				'warte (?:schon )?seit (?:\\d+ |zwei |drei |vier |mehreren )?(?:wochen|tagen|monaten)',
				'(?:immer|noch) (?:noch|immer) (?:nicht|kein(?:e|en)?|nichts)', 'ich warte immer noch',
				'niemand (?:antwortet|meldet sich|ruft zuruck)', 'keine (?:antwort|ruckmeldung|rueckmeldung|reaktion)', 'unverscha(?:e)?mt(?:heit)?', 'frechheit',
				'zumutung', 'inakzeptabel', 'unakzeptabel', 'skandal(?:os|oes)?', 'betrug', 'betru(?:e)?ger', 'abzocke', 'la(?:e)?cherlich', 'nutzlos', 'unfa(?:e)?hig',
				'(?:jetzt|mir) reicht(?:s| es)', 'nase voll', 'zeitverschwendung', 'nie wieder', 'mein anwalt',
				// Italian.
				"(?:ve )?l'ho gia (?:detto|scritto|spiegato|inviato|mandato)", 'quante volte (?:devo|ancora|ve lo)', '(?:seconda|terza|quarta) volta che (?:vi )?(?:scrivo|chiedo|chiamo)', 'ancora (?:niente|nulla|nessuna?)',
				"non (?:ho |l'ho |e |sono )?ancora (?:ricevut|arrivat)[oaie]", "ancora non (?:ho |l'ho |e |sono )?(?:ricevut|arrivat)[oaie]",
				'sto ancora aspettando', 'aspetto ancora', 'nessuno (?:mi )?(?:risponde|richiama)', '(?:nessuna|senza) risposta', 'non rispondete (?:mai|piu)',
				'sono stuf[oa]', 'perdita di tempo', 'inaccettabile', 'inammissibile', 'vergognoso', '(?:una )?vergogna', 'truffa(?:tori)?', 'ridicolo',
				'incompetenti?', 'mai piu',
				// Portuguese (Brazil and Portugal).
				'(?:eu )?ja (?:te |lhe |lhes |vos )?(?:disse|falei|expliquei|enviei|mandei|escrevi|pedi)', 'quantas vezes (?:tenho|vou ter|preciso|mais)',
				'(?:segunda|terceira|quarta) vez que (?:eu )?(?:escrevo|pergunto|ligo|reclamo|entro em contato)',
				'ainda (?:nao (?:recebi|chegou|chegaram|responderam|me responderam|devolveram|resolveram)|nada|sem (?:resposta|retorno|noticias))',
				'(?:continuo|ainda estou|sigo) (?:esperando|a espera|aguardando)', 'ninguem (?:me )?(?:responde|atende|retorna|liga)', 'voces nunca (?:respondem|atendem|retornam)', '(?:sem|nenhuma) (?:resposta|retorno)',
				'estou fart[oa]', 'cansei', 'perda de tempo', 'inaceitavel', 'inadmissivel', 'vergonhoso', '(?:uma )?vergonha', 'golpistas?', '(?:e|isso e) (?:um )?golpe', 'fraude', 'enganacao', 'palhacada',
				'(?:e )?uma piada', 'absurdo', 'incompetentes?', 'desisto', 'nunca mais', 'procon', 'reclame aqui', 'meu advogado',
				// Dutch.
				'(?:ik )?heb (?:het )?(?:u |jullie |je )?(?:al|toch al) (?:gezegd|verteld|uitgelegd|gestuurd|gemaild|gevraagd)', 'hoe vaak (?:nog|moet ik)', '(?:tweede|derde|vierde) keer dat ik', 'voor de (?:tweede|derde|vierde) keer',
				'nog steeds (?:niet|geen|niets|niks|aan het wachten)', 'ik wacht nog steeds', 'niemand (?:reageert|antwoordt|belt (?:me |mij )?terug|neemt op)', '(?:geen|zonder) (?:antwoord|reactie)', 'jullie (?:reageren|antwoorden) (?:nooit|niet)',
				'ik ben het (?:zat|beu)', 'spuugzat', 'tijdverspilling', 'onacceptabel', 'onaanvaardbaar', 'schandalig', '(?:een )?schande', 'oplichting', 'oplichters?',
				'belachelijk', 'nutteloos', 'waardeloos', 'ik geef het op', 'nooit meer', 'mijn advocaat',
			),
			// Displeasure with the product, the order or the service.
			'negative'   => array(
				// English.
				'disappoint(?:ed|ing|ment)', 'unhappy', 'not happy', 'not satisfied', 'dissatisfied', 'terrible', 'awful', 'horrible', 'worst', 'angry', 'upset',
				'annoyed', 'frustrat(?:ed|ing)', 'furious', 'very bad', '(?:poor|bad) quality', 'complaint', 'complain(?:ing)?', 'not impressed', 'rubbish',
				'i want (?:my money back|a refund)', 'refund me', 'taking (?:so|too) long', 'far too long', 'not (?:very |really )?(?:happy|satisfied)',
				'waiting (?:for|since) (?:over |more than )?(?:\\d+|two|three|four|several) (?:weeks|days|months)',
				// French.
				'decue?s?', 'decevante?s?', 'deception', 'mecontente?s?', 'pas (?:tres |vraiment |du tout )?(?:contente?s?|satisfaite?s?)', 'insatisfaite?s?',
				'attends depuis (?:plus de )?(?:\\d+|deux|trois|quatre|plusieurs) (?:jours|semaines|mois)', 'en colere', 'enervee?s?',
				'agacee?s?', 'furieu(?:x|se)', 'tres mauvaise?', 'mauvaise qualite', 'nulle?s?(?! part)', 'catastroph(?:e|ique)', 'lamentable', 'reclamation',
				'plainte', 'remboursez(?:-moi)?', 'je veux (?:etre )?remboursee?', 'je veux (?:mon argent|un remboursement)', 'trop longtemps', "(?:ce n'est |c'est )?pas normal",
				'pas serieux', 'minable', 'degoutee?s?', 'inquiete?s?',
				// Spanish.
				'decepcionad[oa]s?', 'decepcion', 'muy mal', 'mal servicio', 'molest[oa]s?', 'enfadad[oa]s?', 'enojad[oa]s?', 'insatisfech[oa]s?',
				'no estoy (?:muy |nada )?(?:satisfech|content)[oa]', 'llevo (?:\\d+|dos|tres|varias) (?:semanas|dias|meses) esperando', 'horrible', 'pesim[oa]', 'mala calidad', 'queja', 'reclamacion', 'quiero (?:mi dinero|un reembolso)',
				'demasiado tiempo',
				// German.
				'entta(?:e)?usch(?:t|end|ung)', 'unzufrieden', 'nicht (?:sehr |so |ganz )?zufrieden', 'vera(?:e)?rgert', 'wu(?:e)?tend', 'sehr schlecht(?:e|er|es|en)?',
				'schlechte(?:r|n|s)? (?:qualita(?:e)?t|service|kundenservice|erfahrung)', 'schrecklich', 'furchtbar', 'katastroph(?:e|al)', 'mangelhaft', 'beschwerde',
				'reklamation', 'ich will mein geld', 'geld zuru(?:e)?ck', 'viel zu lange', 'a(?:e)?rgerlich',
				// Italian.
				'delus[oa]', 'deludente', 'delusione', 'insoddisfatt[oa]', 'non sono (?:molto |per niente )?(?:soddisfatt|content)[oa]', 'aspetto da (?:\\d+|due|tre|diverse) (?:settimane|giorni|mesi)', 'arrabbiat[oa]', 'infastidit[oa]', 'pessim[oa]',
				'terribile', 'orribile', 'scadente', 'reclamo', 'lamentela', 'voglio (?:un rimborso|i miei soldi|essere rimborsat[oa])', 'troppo tempo',
				// Portuguese.
				'decepcao', 'insatisfeit[oa]s?', 'nao estou (?:muito |nada )?(?:satisfeit|content)[oa]', 'chatead[oa]s?', 'irritad[oa]s?', 'com raiva', 'horrivel', 'terrivel',
				'muito ruim', 'ruim', 'pessimo atendimento', '(?:ma|baixa) qualidade', 'qualidade ruim', 'reclamacao', 'quero (?:o )?(?:meu dinheiro|um reembolso|o reembolso|reembolso)',
				'tempo demais', 'demorando muito', 'estou esperando ha (?:\\d+|dois|duas|tres|varios|varias) (?:dias|semanas|meses)',
				// Dutch.
				'teleurgesteld', 'teleurstellend', 'teleurstelling', 'ontevreden', 'niet (?:erg |zo |echt |helemaal )?tevreden', 'boos', 'kwaad', 'geirriteerd', 'gefrustreerd', 'woedend',
				'(?:heel|erg|zeer) slecht', 'slechte (?:kwaliteit|service|ervaring|klantenservice)', 'vreselijk', 'verschrikkelijk', 'klacht', 'ik wil mijn geld terug', 'geld terug',
				'veel te lang', 'wacht al (?:\\d+|twee|drie|vier|een paar|enkele) (?:dagen|weken|maanden)', 'balen',
			),
			// Things going wrong, said without anger: two of them (or one with shouting) make a negative conversation.
			'trouble'    => array(
				// English.
				'broken', 'damaged', 'defective', 'faulty', 'not working', "doesn't work", 'does not work', 'stopped working', 'never (?:received|arrived|came)',
				'not (?:received|arrived|delivered)', "(?:haven't|have not|didn't|did not) (?:received?|get|got)", 'missing', 'wrong (?:item|product|size|colou?r|order)',
				'not as described', 'late', 'delayed', 'refund', 'charged twice', 'error', 'problem', 'issue', 'lost',
				// French.
				'cassee?s?', 'abimee?s?', 'endommagee?s?', 'defectueu(?:x|se)', 'en panne', "ne (?:marche|fonctionne|charge|s'allume|demarre) (?:plus|pas)",
				'(?:ca|cela|il|elle) (?:ne )?(?:marche|fonctionne) (?:pas|plus)',
				'jamais (?:recue?|arrivee?|livree?)', '(?:pas|rien|toujours pas) (?:recue?|arrivee?|livree?)', "n'(?:est|a) (?:pas|jamais) (?:ete )?(?:arrivee?|livree?|recue?)",
				'manquante?s?', 'il manque', 'mauvais (?:article|produit|colis|modele|taille|coloris)', 'ne correspond (?:pas|plus)', '(?:pas|non) conforme',
				'en retard', 'retard', 'rembourse(?:ment|r)', 'debitee? deux fois', 'erreur', 'probleme', 'souci', 'colis perdu', 'perdue?', "j'attends depuis",
				// Spanish.
				'rot[oa]s?', 'danad[oa]s?', 'estropead[oa]s?', 'defectuos[oa]s?', 'no funciona', 'dejo de funcionar', 'no (?:lo )?he recibido', 'no (?:ha )?llegado',
				'nunca llego', 'faltan?', 'equivocad[oa]', 'retraso', 'retrasad[oa]', 'reembolso', 'problema', 'averiad[oa]', 'perdid[oa]',
				// German.
				'kaputt', 'bescha(?:e)?digt', 'defekt', 'funktioniert nicht', 'geht nicht', 'nicht (?:erhalten|angekommen|geliefert|bekommen)', 'nie angekommen',
				'fehl(?:t|en)', 'falsche(?:s|r|n)? (?:artikel|produkt|gro(?:e)?(?:ss|s)e|bestellung|ware)', 'versp(?:a|ae)t(?:et|ung)', 'ru(?:e)?ckerstattung', 'erstattung',
				'fehler', 'probleme?', 'verloren',
				// Italian.
				'rott[oaie]', 'danneggiat[oaie]', 'difettos[oaie]', 'non funziona', 'ha smesso di funzionare', "non (?:l'ho |ho )?ricevut[oaie]",
				'non (?:e |sono )?(?:ancora )?arrivat[oaie]', 'mai arrivat[oaie]', 'manca(?:no|nte)?', 'sbagliat[oaie]', 'ritardo', 'rimborso', 'errore', 'guasto',
				// Portuguese.
				'quebrad[oa]s?', 'danificad[oa]s?', 'avariad[oa]s?', 'defeituos[oa]s?', 'com defeito', 'nao funciona', 'parou de funcionar', 'nao (?:o |a )?recebi', 'nao chegou',
				'nunca chegou', 'faltando', 'errad[oa]s?', 'atrasad[oa]s?', 'atraso', 'estorno', 'extraviad[oa]s?', 'cobrad[oa] duas vezes', 'erro',
				// Dutch.
				'kapot', 'beschadigd', 'werkt (?:niet|niet meer)', 'doet het niet(?: meer)?', 'niet (?:ontvangen|aangekomen|geleverd|gekregen)', 'nooit (?:ontvangen|aangekomen)',
				'ontbreekt', 'ontbreken', 'verkeerde? (?:artikel|product|maat|kleur|bestelling)', 'vertraagd', 'vertraging', 'te laat', 'terugbetaling', 'restitutie',
				'fout', 'probleem', 'verloren', 'kwijt', 'twee keer afgeschreven',
			),
			// Praise, thanks for a solution.
			'positive'   => array(
				// English.
				'thank you (?:so|very) much', 'thanks (?:a lot|so much)', 'many thanks', 'much appreciated', 'perfect', 'great', 'excellent', 'amazing', 'awesome',
				'wonderful', 'fantastic', 'brilliant', 'love it', '(?:very|so) helpful', 'that works', "that's (?:solved|sorted)", '(?:problem|issue) (?:solved|sorted)',
				'all good', 'very happy',
				// French.
				'merci (?:beaucoup|infiniment|bien|mille fois)', 'un grand merci', 'mille mercis', 'parfait(?:e|ement)?', 'super', 'genial(?:e)?', 'excellente?',
				'formidable', 'impeccable', 'nickel', 'bravo', 'au top', 'top', 'trop bien', 'ravie?s?', 'tres (?:bien|contente?|satisfaite?|gentil(?:le)?|aimable)',
				"c'est (?:bon|regle|resolu|parfait)", "(?:ca|cela) (?:marche|fonctionne)(?! pas| plus| toujours pas)", 'probleme (?:resolu|regle)',
				// Spanish.
				'(?:muchas|mil|muchisimas) gracias', 'perfect[oa]', 'excelente', 'estupend[oa]', 'fantastic[oa]', 'muy amable', 'muy bien', 'me encanta',
				'(?:esta )?(?:solucionado|resuelto)', 'funciona (?:perfectamente|bien)',
				// German.
				'vielen dank', 'danke (?:schon|sehr|vielmals)', 'dankeschon', 'perfekt', 'toll', 'ausgezeichnet', 'hervorragend', 'wunderbar',
				'sehr gut', 'sehr zufrieden', 'hat geklappt', 'funktioniert (?:wieder|jetzt)', 'gelo(?:e)?st',
				// Italian.
				'grazie (?:mille|tante|infinite)', 'molte grazie', 'perfett[oa]', 'ottim[oa]', 'eccellente', 'fantastic[oa]', 'gentilissim[oa]', 'molto gentile',
				'tutto (?:ok|bene|risolto|a posto)', 'risolto', 'funziona (?:di nuovo|ora|adesso)', 'bravissim[oi]',
				// Portuguese.
				'muito obrigad[oa]', 'obrigad[oa] (?:mesmo|pela ajuda)', 'perfeit[oa]', 'otim[oa]', 'maravilh(?:a|os[oa])', 'muito (?:bom|boa|gentil|satisfeit[oa])', 'adorei',
				'(?:foi |esta )?resolvido', 'deu certo', 'funcion(?:a|ou) (?:bem|perfeitamente|agora)', 'nota dez',
				// Dutch.
				'heel erg bedankt', 'hartelijk (?:dank|bedankt)', 'bedankt voor (?:de|uw|je|jullie) hulp', 'geweldig', 'fantastisch', 'uitstekend',
				'(?:heel|erg|zeer) (?:goed|fijn|blij|tevreden|vriendelijk)', 'opgelost', 'het werkt (?:weer|nu)', 'werkt weer', 'helemaal goed',
			),
		);
		/**
		 * Words and phrases the mood is read from (lower case, without accents, regular-expression fragments).
		 * Kinds: frustrated, negative, trouble (a problem told calmly), positive.
		 *
		 * @param array $signals Kind => fragments.
		 */
		return (array) apply_filters( 'ecomai_sentiment_signals', $signals );
	}

	/**
	 * The regular expressions, built once.
	 *
	 * @return array
	 */
	private static function compiled() {
		if ( null !== self::$compiled ) {
			return self::$compiled;
		}
		$wrap = function ( $list ) {
			$list = array_values( array_filter( array_map( 'strval', (array) $list ), 'strlen' ) );
			if ( ! $list ) {
				return '/(?!)/u';
			}
			// Longest first, so a phrase wins over the single word it contains.
			usort( $list, function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			} );
			return '/(?<![\p{L}\p{N}])(?:' . implode( '|', $list ) . ')(?![\p{L}\p{N}])/u';
		};
		$signals  = self::signals();
		$compiled = array();
		foreach ( array( 'frustrated', 'negative', 'trouble', 'positive' ) as $kind ) {
			$compiled[ $kind ] = $wrap( $signals[ $kind ] ?? array() );
		}
		// "pas de souci", "no problem", "kein Problem": politeness, not a problem.
		$compiled['neutral'] = $wrap( array(
			'(?:pas de|aucun|sans) (?:probleme|souci)s?', "(?:ce n'est )?pas grave", 'no problem(?:o|s)?', 'not a problem', 'no (?:issue|worries)', 'no hay problema',
			'(?:ningun|sin) problema', 'kein problem', 'keine sorge', 'nessun problema', "non c'e problema",
			'sem problemas?', 'nao (?:tem|ha) problema', 'geen probleem', 'geen zorgen',
		) );
		$compiled['resolved'] = $wrap( array(
			'(?:probleme|souci|problem|issue|problema|panne|probleem) (?:(?:is|foi|esta) )?(?:resolu|regle|solved|sorted|fixed|resuelto|solucionado|risolto|gelo(?:e)?st|behoben|resolvido|opgelost)',
		) );
		// Praise said with a negation: "pas super", "not great", "nicht zufrieden", "no estoy contento".
		$compiled['negated'] = $wrap( array(
			"(?:pas|not|no|nicht|non|nie|kein(?:e|en)?|isn't|wasn't|aucun|sans|sin|senza|ohne|nao|nem|sem|niet|geen|nooit|zonder)(?: (?:tres|vraiment|du tout|really|very|so|too|muy|tan|molto|cosi|sehr|ganz|wirklich|es|est|ist|is|was|era|war|etait|e|estoy|sono|bin|muito|tao|esta|estou|ficou|foi|erg|heel|zo|echt|helemaal|ben|was)){0,2} (?:super|parfait(?:e|ement)?|genial(?:e)?|top|great|perfect|excellent(?:e)?|bien|helpful|good|gut|buen[oa]|bene|buon[oa]|contente?|content[oa]|satisfaite?|satisfech[oa]|soddisfatt[oa]|zufrieden|happy|toll|prima|ottim[oa]|perfekt|perfett[oa]|perfect[oa]|resolu|regle|solved|resuelto|risolto|gelo(?:e)?st|bom|boa|otim[oa]|perfeit[oa]|satisfeit[oa]|resolvido|tevreden|goed|geweldig|fijn|blij|opgelost)",
		) );
		self::$compiled = $compiled;
		return $compiled;
	}

	/* ------------------------------------------------------------------
	 * One-time re-scoring of existing conversations (2.10.18)
	 * ---------------------------------------------------------------- */

	/** Progress of the re-scoring: { state: pending|done, after: last conversation id, done: count }. */
	const RESCORE_OPTION = 'ecomai_sentiment_rescore';

	/** WP-Cron event that re-scores the next batch. */
	const RESCORE_EVENT = 'ecomai_sentiment_rescore';

	/** Conversations read per run. */
	const RESCORE_BATCH = 200;

	/**
	 * Plans the re-scoring once (called by the update step, ECOMAI_DB_Migration::run()).
	 * Conversations saved before 2.10.18 kept a mood read by the old rules, mostly "neutral".
	 */
	public static function plan_rescore() {
		$state = get_option( self::RESCORE_OPTION, array() );
		if ( is_array( $state ) && ! empty( $state['state'] ) ) {
			return;
		}
		update_option( self::RESCORE_OPTION, array( 'state' => 'pending', 'after' => 0, 'done' => 0 ), false );
		if ( ! wp_next_scheduled( self::RESCORE_EVENT ) ) {
			wp_schedule_single_event( time() + 60, self::RESCORE_EVENT );
		}
	}

	/**
	 * Re-scores the next batch of conversations, oldest first, then plans the next run until all
	 * are done. Uses the same rules as a new message (stars win until the customer writes again)
	 * and never moves a conversation's "last updated" time.
	 *
	 * @return int Conversations read in this run.
	 */
	public static function rescore_batch() {
		global $wpdb;
		$state = get_option( self::RESCORE_OPTION, array() );
		if ( ! is_array( $state ) || 'pending' !== ( $state['state'] ?? '' ) || ! function_exists( 'ECOMAI' ) || ! ECOMAI()->conversation ) {
			return 0;
		}
		$table = $wpdb->prefix . 'ecomai_conversations';
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, session_id FROM {$table} WHERE id > %d ORDER BY id ASC LIMIT %d", (int) ( $state['after'] ?? 0 ), self::RESCORE_BATCH ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $rows as $row ) {
			ECOMAI()->conversation->auto_sentiment( (string) $row->session_id );
			$state['after'] = (int) $row->id;
			$state['done']  = (int) ( $state['done'] ?? 0 ) + 1;
		}
		if ( count( (array) $rows ) < self::RESCORE_BATCH ) {
			$state['state'] = 'done';
			$state['at']    = time();
		} elseif ( ! wp_next_scheduled( self::RESCORE_EVENT ) ) {
			wp_schedule_single_event( time() + 30, self::RESCORE_EVENT );
		}
		update_option( self::RESCORE_OPTION, $state, false );
		return count( (array) $rows );
	}
}
