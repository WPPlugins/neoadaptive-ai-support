<?php
/**
 * API handler: sends chat requests to the AI provider.
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ECOMAI_API_Handler
 *
 * Talks to the AI providers (OpenAI, Google Gemini, DeepSeek, and the provider connected in
 * WordPress's own AI settings).
 */
class ECOMAI_API_Handler {

	/** Option key prefix for encrypted API keys. */
	const KEY_OPTION_PREFIX = 'ecomai_enc_api_key_';

	/**
	 * Per-model pricing table (USD per 1M tokens).
	 *
	 * Used by the Cost Estimator card on the Behavior page to project
	 * per-message / per-conversation / monthly costs based on the admin's
	 * active provider+model and measured prompt size.
	 *
	 * Format per model: array( input, output, cached_input ).
	 *   - input         = price per 1M tokens for full-price input
	 *   - output        = price per 1M tokens for AI-generated output
	 *   - cached_input  = price per 1M tokens for tokens read from prompt cache
	 *                     (when the provider supports caching). For providers
	 *                     that don't support caching, set this equal to input.
	 *
	 * Numbers are the providers' list prices read on 2026-11-26. Pricing changes; this table
	 * should be reviewed periodically. The Cost Estimator card has an
	 * inline note pointing admins to the provider's pricing page.
	 *
	 * Models not listed here fall back to the provider's default model.
	 * An unknown provider falls back to the price of OpenAI's default model.
	 */
	const OPENAI_PRICING = array(
		// Each provider's first row is its default model: a model missing from the list is priced like it.
		'openai' => array(
			'gpt-6-luna'    => array( 0.10, 0.50, 0.01 ),
			'gpt-6.2-sol'   => array( 2.00, 10.00, 0.10 ),
			'gpt-6.1-sol'   => array( 2.00, 10.00, 0.10 ),
			'gpt-6-sol'     => array( 2.00, 10.00, 0.20 ),
			'gpt-6.1-terra' => array( 1.00, 5.00, 0.05 ),
			'gpt-6.2-astra' => array( 8.00, 40.00, 0.40 ),
			'gpt-6-astra'   => array( 10.00, 50.00, 1.00 ),
			'gpt-5.6-luna'  => array( 0.20, 1.20, 0.02 ),
			'gpt-5.6-terra' => array( 2.00, 12.00, 0.20 ),
			'gpt-5.6-sol'   => array( 4.00, 20.00, 0.40 ),
			'gpt-5.5'       => array( 5.00, 30.00, 0.50 ),
			'gpt-5.4'       => array( 2.50, 15.00, 0.25 ),
			'gpt-5.4-mini'  => array( 0.75, 4.50, 0.075 ),
			'gpt-5.4-nano'  => array( 0.20, 1.25, 0.02 ),
			'gpt-5.2'       => array( 1.75, 14.00, 0.175 ),
			'gpt-5.1'       => array( 1.25, 10.00, 0.125 ),
			// Switched off by OpenAI on 14 January 2027.
			'gpt-4o'        => array( 2.50, 10.00, 1.25 ),
			'gpt-4o-mini'   => array( 0.15, 0.60, 0.075 ),
			'gpt-4.1'       => array( 2.00, 8.00, 0.50 ),
			'gpt-4.1-mini'  => array( 0.40, 1.60, 0.10 ),
		),
		'gemini'   => array(
			// Google does not publish which model its "latest" names point to; they are priced as the newest of their line.
			'gemini-flash-latest'      => array( 0.75, 3.75, 0.075 ),
			'gemini-flash-lite-latest' => array( 0.30, 2.50, 0.03 ),
			'gemini-3.8-flash'         => array( 0.75, 3.75, 0.075 ),
			'gemini-3.6-flash'         => array( 0.75, 3.75, 0.075 ),
			'gemini-3.5-flash-lite'    => array( 0.30, 2.50, 0.03 ),
			'gemini-4-hydrogen'        => array( 1.50, 7.50, 0.075 ),
			'gemini-4-neon'            => array( 3.00, 15.00, 0.15 ),
			'gemini-4-carbon'          => array( 4.00, 20.00, 0.20 ),
			'gemini-4-argon'           => array( 4.00, 20.00, 0.20 ),
		),
		'deepseek' => array(
			// Daytime prices; DeepSeek charges half outside its busy hours.
			'deepseek-flash'  => array( 0.30, 1.20, 0.006 ),
			'deepseek-v4-pro' => array( 1.32, 3.96, 0.044 ),
		),
	);

	/**
	 * Models whose provider has announced the day they stop answering (provider|model => date),
	 * for the screens that cannot ask the provider (no key saved yet).
	 */
	const ENDING_MODELS = array(
		'openai|gpt-4o'       => '2027-01-14',
		'openai|gpt-4o-mini'  => '2027-01-14',
		'openai|gpt-4.1'      => '2027-01-14',
		'openai|gpt-4.1-mini' => '2027-01-14',
	);

	/**
	 * Built-in providers, in the order of the settings screen.
	 */
	const BUILT_IN_PROVIDERS = array( 'openai', 'gemini', 'deepseek' );

	/**
	 * "WordPress AI": the AI providers connected in WordPress (Settings > Connectors, WordPress 7.0+),
	 * reached through WordPress's own AI client.
	 */
	const WP_AI = 'wordpress';

	/**
	 * Default model of each built-in provider.
	 */
	const BUILT_IN_DEFAULT_MODELS = array(
		'openai'   => 'gpt-6-luna',
		'gemini'   => self::GEMINI_DEFAULT,
		'deepseek' => 'deepseek-flash',
	);

	/**
	 * Providers this site can use: OpenAI, Google Gemini and DeepSeek, plus WordPress AI when
	 * WordPress offers it. The list can be filtered.
	 *
	 * @return string[]
	 */
	public static function providers() {
		$own       = self::wp_ai_available() ? array_merge( self::BUILT_IN_PROVIDERS, array( self::WP_AI ) ) : self::BUILT_IN_PROVIDERS;
		$providers = apply_filters( 'ecomai_ai_providers', $own );
		return is_array( $providers ) && $providers ? array_values( array_unique( array_map( 'strval', $providers ) ) ) : $own;
	}

	/**
	 * Preview mode: the "Live Preview" of the plugin on WordPress.org (a temporary WordPress Playground
	 * site) has no AI key, so the chat gives sample answers from the shop's products instead of
	 * staying hidden. Switched on only by the constant ECOMAI_DEMO_MODE, which that preview defines,
	 * and only while no AI key is set.
	 *
	 * @return bool
	 */
	public static function demo_mode() {
		return defined( 'ECOMAI_DEMO_MODE' ) && ECOMAI_DEMO_MODE;
	}

	/**
	 * Sample answer of the preview mode, labelled as such: a product the message names, how order
	 * tracking works, or what to try.
	 *
	 * @param array $messages Conversation ({ role, content }), the visitor's message last.
	 * @return string
	 */
	public static function demo_reply( array $messages ) {
		$text = '';
		foreach ( array_reverse( $messages ) as $m ) {
			if ( is_array( $m ) && 'user' === ( $m['role'] ?? '' ) ) {
				$text = trim( (string) ( $m['content'] ?? '' ) );
				break;
			}
		}
		$note = __( '(Preview: this is a sample answer. With an AI key, the assistant answers any question from your products, pages and documents.)', 'neoadaptive-ai-support' );
		$shop = class_exists( 'WooCommerce' ) && function_exists( 'ECOMAI' ) && isset( ECOMAI()->woocommerce );

		if ( $shop && '' !== $text ) {
			$ids = ECOMAI()->woocommerce->find_products_matching( $text, 1 );
			$product = $ids ? wc_get_product( (int) $ids[0] ) : null;
			if ( $product ) {
				$desc = wp_trim_words( wp_strip_all_tags( $product->get_short_description() ? $product->get_short_description() : $product->get_description() ), 30 );
				/* translators: 1: product name, 2: price, 3: short description */
				return trim( sprintf( __( 'Here is what I found: %1$s, %2$s. %3$s', 'neoadaptive-ai-support' ), $product->get_name(), html_entity_decode( wp_strip_all_tags( wc_price( (float) $product->get_price() ) ), ENT_QUOTES, 'UTF-8' ), $desc ) ) . "\n\n" . $note;
			}
		}
		if ( preg_match( '/\b(order|track|tracking|parcel|delivery|commande|suivi|colis|livraison)\b/iu', $text ) ) {
			return __( 'To follow an order, I ask for its number and the e-mail address used for it, then show its status and tracking link. A signed-in customer sees their recent orders at once.', 'neoadaptive-ai-support' ) . "\n\n" . $note;
		}
		$example = '';
		if ( $shop ) {
			$any = wc_get_products( array( 'status' => 'publish', 'limit' => 1, 'return' => 'objects' ) );
			$example = $any ? $any[0]->get_name() : '';
		}
		$hello = '' !== $example
			/* translators: %s: a product name of the shop */
			? sprintf( __( 'Hello! This is a preview of the shop assistant. Ask me about a product, for example "%s", or about an order.', 'neoadaptive-ai-support' ), $example )
			: __( 'Hello! This is a preview of the shop assistant. Ask me about a product or about an order.', 'neoadaptive-ai-support' );
		return $hello . "\n\n" . $note;
	}

	/**
	 * Whether this WordPress has its own AI client (WordPress 7.0+) and lets this request use it.
	 *
	 * @return bool
	 */
	public static function wp_ai_available() {
		return function_exists( 'wp_ai_client_prompt' ) && function_exists( 'wp_supports_ai' ) && wp_supports_ai();
	}

	/**
	 * Id of a provider of this plugin in WordPress Settings > Connectors ("gemini" is "google" there).
	 *
	 * @param string $provider Provider slug.
	 * @return string
	 */
	public static function connector_id( $provider ) {
		$map = array( 'gemini' => 'google' );
		$id  = sanitize_key( (string) $provider );
		return $map[ $id ] ?? $id;
	}

	/**
	 * Key of a provider saved in WordPress Settings > Connectors (WordPress 7.0+), read the way
	 * WordPress reads it: environment variable, then PHP constant, then the saved setting.
	 *
	 * @param string $provider Provider slug.
	 * @return string '' when WordPress has no such key.
	 */
	public static function connector_api_key( $provider ) {
		if ( ! function_exists( 'wp_get_connector' ) ) {
			return '';
		}
		// Ask only for a connector WordPress knows: asking for another one raises a notice.
		$id = self::connector_id( $provider );
		if ( function_exists( 'wp_is_connector_registered' ) ) {
			if ( ! wp_is_connector_registered( $id ) ) {
				return '';
			}
		} elseif ( ! function_exists( 'wp_get_connectors' ) || ! array_key_exists( $id, (array) wp_get_connectors() ) ) {
			return '';
		}
		$connector = wp_get_connector( $id );
		$auth      = is_array( $connector ) && isset( $connector['authentication'] ) && is_array( $connector['authentication'] ) ? $connector['authentication'] : array();
		if ( 'api_key' !== ( $auth['method'] ?? '' ) ) {
			return '';
		}
		$env = (string) ( $auth['env_var_name'] ?? '' );
		if ( '' !== $env ) {
			$value = getenv( $env );
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				return trim( $value );
			}
		}
		$constant = (string) ( $auth['constant_name'] ?? '' );
		if ( '' !== $constant && defined( $constant ) && is_string( constant( $constant ) ) && '' !== trim( constant( $constant ) ) ) {
			return trim( constant( $constant ) );
		}
		$setting = (string) ( $auth['setting_name'] ?? '' );
		$value   = '' !== $setting ? get_option( $setting, '' ) : '';
		return is_string( $value ) ? trim( $value ) : '';
	}

	/**
	 * Providers connected in WordPress that its AI client can use now: the provider's plugin is
	 * active and, when it needs a key, a key is saved.
	 *
	 * @return array<string,string> Connector id => name.
	 */
	public static function wp_ai_connected() {
		if ( ! self::wp_ai_available() || ! function_exists( 'wp_get_connectors' ) ) {
			return array();
		}
		$out = array();
		foreach ( (array) wp_get_connectors() as $id => $connector ) {
			if ( 'ai_provider' !== ( $connector['type'] ?? '' ) ) {
				continue;
			}
			$active = $connector['plugin']['is_active'] ?? null;
			try {
				$active = is_callable( $active ) ? (bool) call_user_func( $active ) : false;
			} catch ( \Throwable $e ) {
				$active = false;
			}
			if ( ! $active ) {
				continue;
			}
			if ( 'api_key' === ( $connector['authentication']['method'] ?? '' ) && '' === self::connector_api_key( (string) $id ) ) {
				continue;
			}
			$out[ (string) $id ] = (string) ( $connector['name'] ?? $id );
		}
		return $out;
	}

	/**
	 * Providers whose account balance can be shown on the AI Provider screen.
	 *
	 * @return string[] Provider slugs.
	 */
	public static function balance_providers() {
		/**
		 * Filters the providers whose account balance can be looked up.
		 *
		 * @param string[] $providers Provider slugs.
		 */
		return array_values( array_unique( array_map( 'strval', (array) apply_filters( 'ecomai_ai_balance_providers', array( 'deepseek', 'openai', 'gemini' ) ) ) ) );
	}

	/**
	 * OpenAI chat models offered before the live list can be fetched (no key
	 * saved yet).
	 *
	 * @return array[] Rows of { id, name }.
	 */
	public static function default_openai_models() {
		return array(
			array( 'id' => 'gpt-6-luna', 'name' => 'gpt-6-luna' ),
			array( 'id' => 'gpt-6.1-terra', 'name' => 'gpt-6.1-terra' ),
			array( 'id' => 'gpt-6.2-sol', 'name' => 'gpt-6.2-sol' ),
		);
	}

	/**
	 * Price list per provider and model (USD per million tokens: input,
	 * output, cached input), used by the cost estimator.
	 *
	 * @return array
	 */
	public static function pricing() {
		$pricing = apply_filters( 'ecomai_ai_pricing', self::OPENAI_PRICING );
		return is_array( $pricing ) && ! empty( $pricing['openai'] ) && is_array( $pricing['openai'] ) ? $pricing : self::OPENAI_PRICING;
	}

	/**
	 * Resolves pricing for a given provider+model.
	 *
	 * Returns an array of [ input, output, cached_input ] in USD per 1M tokens.
	 * Falls back to:
	 *   - provider's first listed model if the requested model isn't in the table
	 *   - the price of OpenAI's default model if the provider isn't recognized
	 *
	 * @param string $provider Provider slug (e.g. 'openai', 'gemini').
	 * @param string $model    Model ID (e.g. 'gpt-6-luna').
	 * @return array { 'input': float, 'output': float, 'cached_input': float, 'matched_model': string, 'is_approximate': bool }
	 */
	public static function get_model_pricing( $provider, $model ) {
		$provider = strtolower( trim( (string) $provider ) );
		$model    = trim( (string) $model );
		$pricing  = self::pricing();

		if ( isset( $pricing[ $provider ] ) && isset( $pricing[ $provider ][ $model ] ) ) {
			$row = $pricing[ $provider ][ $model ];
			return array(
				'input'         => $row[0],
				'output'        => $row[1],
				'cached_input'  => isset( $row[2] ) ? $row[2] : $row[0],
				'matched_model' => $model,
				'is_approximate'   => false,
			);
		}

		// Otherwise the provider's first listed model.
		if ( isset( $pricing[ $provider ] ) && ! empty( $pricing[ $provider ] ) ) {
			$first_model = array_key_first( $pricing[ $provider ] );
			$row = $pricing[ $provider ][ $first_model ];
			return array(
				'input'         => $row[0],
				'output'        => $row[1],
				'cached_input'  => isset( $row[2] ) ? $row[2] : $row[0],
				'matched_model' => $first_model,
				'is_approximate'   => true,
			);
		}

		// Unknown provider: priced like OpenAI's default model.
		$first = array_key_first( $pricing['openai'] );
		$row   = $pricing['openai'][ $first ];
		return array(
			'input'         => $row[0],
			'output'        => $row[1],
			'cached_input'  => isset( $row[2] ) ? $row[2] : $row[0],
			'matched_model' => $first,
			'is_approximate'   => true,
		);
	}

	/**
	 * Counts one AI request against the day's ceiling and says whether it may go ahead.
	 *
	 * A plugin that answers the public can be made to spend its owner's AI credit: a script
	 * hammering the chat, a task in a loop, a mistake in a setting. The per-minute limits slow
	 * that down; this stops it. The ceiling counts requests (the unit a shop owner can reason
	 * about), is on by default at a level far above a busy shop's day, and tells the owner by
	 * e-mail once when it is reached. 0 switches it off.
	 *
	 * @return true|WP_Error
	 */
	public static function count_request() {
		$budget = self::monthly_budget();
		if ( $budget > 0 && self::spend_this_month() >= $budget ) {
			if ( wp_date( 'Ym' ) !== get_option( 'ecomai_ai_budget_mailed' ) ) {
				update_option( 'ecomai_ai_budget_mailed', wp_date( 'Ym' ), false );
				// In the site's language, whoever's message reached the budget.
				ECOMAI_Core::in_team_language(
					function () use ( $budget ) {
						self::mail_owner(
							/* translators: %s: site name. */
							sprintf( __( '[%s] The assistant reached its monthly AI budget', 'neoadaptive-ai-support' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
							/* translators: %s: monthly budget. */
							sprintf( __( "The assistant has spent its monthly AI budget of %s (estimated from the providers' list prices).\n\nUntil the end of the month it tells customers it has a technical problem and offers to pass them to your team. Raise the budget in Settings > Behavior to start it again.", 'neoadaptive-ai-support' ), self::format_usd( $budget ) )
						);
					}
				);
			}
			return new WP_Error( 'ecomai_monthly_budget', __( 'The monthly AI budget has been reached.', 'neoadaptive-ai-support' ) );
		}
		$limit = (int) apply_filters( 'ecomai_ai_daily_limit', (int) get_option( 'ecomai_ai_daily_limit', 5000 ) );
		if ( $limit <= 0 ) {
			return true;
		}
		$key  = 'ecomai_ai_usage_' . wp_date( 'Ymd' );
		$used = (int) get_option( $key, 0 );
		if ( $used >= $limit ) {
			if ( ! get_transient( 'ecomai_ai_limit_mail' ) ) {
				set_transient( 'ecomai_ai_limit_mail', 1, DAY_IN_SECONDS );
				$to = sanitize_email( (string) get_option( 'ecomai_escalation_email', get_option( 'admin_email' ) ) );
				if ( $to ) {
					// In the site's language, whoever's message reached the limit.
					ECOMAI_Core::in_team_language(
						function () use ( $to, $limit ) {
							wp_mail(
								$to,
								/* translators: %s: site name. */
								sprintf( __( '[%s] The assistant reached its daily limit of AI requests', 'neoadaptive-ai-support' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
								/* translators: %d: number of requests. */
								sprintf( __( "The assistant has made %d AI requests today, which is the daily limit set in Settings > Behavior.\n\nUntil midnight (site time) it tells customers it has a technical problem and offers to pass them to your team.\n\nIf this is normal traffic, raise the limit. If it is not, someone may be abusing the chat: look at today's conversations.", 'neoadaptive-ai-support' ), $limit ) . "\n\n" . admin_url( 'admin.php?page=ecomai-settings-behavior' )
							);
						}
					);
				}
			}
			return new WP_Error( 'ecomai_daily_limit', __( 'The daily limit of AI requests has been reached.', 'neoadaptive-ai-support' ) );
		}
		update_option( $key, $used + 1, false );
		if ( 0 === $used ) {
			delete_option( 'ecomai_ai_usage_' . wp_date( 'Ymd', time() - 2 * DAY_IN_SECONDS ) ); // Keep yesterday, drop the day before.
		}
		return true;
	}

	/**
	 * What the AI requests of this page load cost, in US dollars, and how many there were.
	 *
	 * @var float
	 */
	private static $request_cost = 0.0;

	/**
	 * Number of priced AI requests in this page load.
	 *
	 * @var int
	 */
	private static $request_calls = 0;

	/**
	 * The monthly AI budget in US dollars (0 = none).
	 *
	 * @return float
	 */
	public static function monthly_budget() {
		return max( 0.0, (float) apply_filters( 'ecomai_ai_monthly_budget', (float) get_option( 'ecomai_ai_monthly_budget', 0 ) ) );
	}

	/**
	 * Estimated AI spending this month (site time), in US dollars, from the providers' list prices.
	 *
	 * @return float
	 */
	public static function spend_this_month() {
		return (float) get_option( 'ecomai_ai_spend_' . wp_date( 'Ym' ), 0 );
	}

	/**
	 * Records the tokens of one answered request: its estimated cost is added to the month and to
	 * this page load (then to the conversation). The owner is e-mailed once a month when 80% of the
	 * monthly budget is used.
	 *
	 * @param string $provider Provider.
	 * @param string $model    Model.
	 * @param int    $input    Input tokens (cached ones included).
	 * @param int    $output   Output tokens.
	 * @param int    $cached   Cached input tokens.
	 * @return float Cost of this request.
	 */
	public static function record_usage( $provider, $model, $input, $output, $cached = 0 ) {
		$input  = max( 0, (int) $input );
		$output = max( 0, (int) $output );
		$cached = min( $input, max( 0, (int) $cached ) );
		if ( 0 === $input && 0 === $output ) {
			return 0.0;
		}
		$price = self::get_model_pricing( $provider, $model );
		$cost  = ( ( $input - $cached ) * (float) $price['input'] + $cached * (float) $price['cached_input'] + $output * (float) $price['output'] ) / 1000000;
		self::$request_cost += $cost;
		++self::$request_calls;

		$key    = 'ecomai_ai_spend_' . wp_date( 'Ym' );
		$before = (float) get_option( $key, 0 );
		$after  = $before + $cost;
		update_option( $key, $after, false );
		$budget = self::monthly_budget();
		if ( $budget > 0 && $before < 0.8 * $budget && $after >= 0.8 * $budget && wp_date( 'Ym' ) !== get_option( 'ecomai_ai_budget_warned' ) ) {
			update_option( 'ecomai_ai_budget_warned', wp_date( 'Ym' ), false );
			// In the site's language, whoever's message crossed the threshold.
			ECOMAI_Core::in_team_language(
				function () use ( $after, $budget ) {
					self::mail_owner(
						/* translators: %s: site name. */
						sprintf( __( '[%s] The assistant has used 80%% of its monthly AI budget', 'neoadaptive-ai-support' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
						/* translators: 1: amount spent, 2: monthly budget. */
						sprintf( __( "The assistant has spent about %1\$s of AI this month, out of a monthly budget of %2\$s (estimated from the providers' list prices).\n\nWhen the budget is reached, the assistant stops calling the AI until the end of the month and offers customers your team instead. You can raise the budget in Settings > Behavior.", 'neoadaptive-ai-support' ), self::format_usd( $after ), self::format_usd( $budget ) )
					);
				}
			);
		}
		return $cost;
	}

	/**
	 * Takes what the AI requests of this page load cost, and starts counting again.
	 *
	 * @return array { cost: float, calls: int }
	 */
	public static function take_request_cost() {
		$out                 = array( 'cost' => self::$request_cost, 'calls' => self::$request_calls );
		self::$request_cost  = 0.0;
		self::$request_calls = 0;
		return $out;
	}

	/**
	 * An amount in US dollars, with more decimals for small amounts.
	 *
	 * @param float $amount Amount.
	 * @return string
	 */
	public static function format_usd( $amount ) {
		$amount = (float) $amount;
		return '$' . number_format_i18n( $amount, $amount > 0 && $amount < 0.01 ? 4 : 2 );
	}

	/**
	 * An e-mail to the address that receives the plugin's alerts.
	 *
	 * @param string $subject Subject.
	 * @param string $body    Body.
	 * @return void
	 */
	private static function mail_owner( $subject, $body ) {
		$to = sanitize_email( (string) get_option( 'ecomai_escalation_email', get_option( 'admin_email' ) ) );
		if ( $to ) {
			wp_mail( $to, $subject, $body . "\n\n" . admin_url( 'admin.php?page=ecomai-settings-behavior' ) );
		}
	}

	/**
	 * AI requests made today and the ceiling, for the admin.
	 *
	 * @return array { used: int, limit: int }
	 */
	public static function requests_today() {
		return array(
			'used'  => (int) get_option( 'ecomai_ai_usage_' . wp_date( 'Ymd' ), 0 ),
			'limit' => (int) apply_filters( 'ecomai_ai_daily_limit', (int) get_option( 'ecomai_ai_daily_limit', 5000 ) ),
		);
	}

	/**
	 * Sends a completion request to the provider chosen in the settings.
	 *
	 * @param string $system_prompt System / instruction prompt.
	 * @param array  $messages      Conversation history [{role, content}].
	 * @return string|WP_Error The assistant reply or WP_Error on failure.
	 */
	public function complete( $system_prompt, array $messages ) {
		$provider = $this->usable_provider( (string) get_option( 'ecomai_provider', 'openai' ) );
		if ( self::demo_mode() && ! $this->has_credentials( $provider ) ) {
			return self::demo_reply( $messages );
		}
		$config = $this->get_provider_config( $provider );
		if ( is_wp_error( $config ) ) {
			ecomai_log( '[ECOMAI API] Provider config failed for "' . $provider . '": ' . $config->get_error_message() );
			return $config;
		}
		// Counted once a request can really be sent.
		$allowed = self::count_request();
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$response = $this->dispatch( $provider, $config, $system_prompt, $messages );

		// The provider retired the chosen model, or closed it to this account: answer with its
		// current model instead of failing every customer until someone changes a setting.
		if ( self::model_gone( $response ) ) {
			$current = $this->preferred_model( $provider );
			if ( '' !== $current && $current !== ( $config['model'] ?? '' ) ) {
				$retry_config = $this->get_provider_config( $provider, $current );
				$second       = is_wp_error( $retry_config ) ? $retry_config : $this->dispatch( $provider, $retry_config, $system_prompt, $messages );
				if ( ! is_wp_error( $second ) && is_string( $second ) && '' !== trim( $second ) ) {
					self::note_model_replaced( $provider, (string) $config['model'], $current, $response );
					$response = $second;
				}
			}
		}

		// An empty or whitespace-only answer counts as a failure: some providers return 200 with
		// an empty content field when they refuse to answer, and the customer would see a blank bubble.
		if ( ! is_wp_error( $response ) && ( ! is_string( $response ) || trim( $response ) === '' ) ) {
			ecomai_log( '[ECOMAI API] Provider "' . $provider . '" returned an empty reply — treating as failure.' );
			$response = new WP_Error( 'empty_reply', 'Provider returned an empty response.' );
		}

		if ( is_wp_error( $response ) ) {
			ecomai_log( '[ECOMAI API] Provider "' . $provider . '" failed: ' . $response->get_error_code() . ' — ' . $response->get_error_message() );
		}

		return $response;
	}

	/**
	 * The provider a request is really sent to.
	 *
	 * @param string $provider Requested provider slug.
	 * @return string
	 */
	protected function usable_provider( $provider ) {
		if ( self::WP_AI === $provider && self::wp_ai_available() ) {
			return $provider;
		}
		return in_array( $provider, self::BUILT_IN_PROVIDERS, true ) ? $provider : 'openai';
	}

	/**
	 * Fixed model list of a provider that has no "list models" address.
	 *
	 * @param string $provider Provider slug.
	 * @return array[]
	 */
	protected function listed_models( $provider ) {
		switch ( $provider ) {
			case 'gemini':
				// The list comes from Google itself (see gemini_live_models()): the models change
				// several times a year and a list written here is wrong within months.
				$out = array();
				foreach ( self::gemini_live_models() as $id => $label ) {
					$out[] = array( 'id' => $id, 'name' => $label );
				}
				return $out;

			case 'deepseek':
				return array(
					array( 'id' => 'deepseek-flash', 'name' => 'DeepSeek Flash' ),
					array( 'id' => 'deepseek-v4-pro', 'name' => 'DeepSeek V4 Pro' ),
				);

			default:
				return array();
		}
	}

	/**
	 * Connection test of one provider.
	 *
	 * @param string $provider     Provider slug.
	 * @param array  $test_config  Provider settings with a tiny answer size.
	 * @param string $test_system  System prompt of the test.
	 * @param array  $test_message Messages of the test.
	 * @return int|WP_Error Number of models, or the error.
	 */
	protected function test_provider( $provider, $test_config, $test_system, $test_message ) {
		switch ( $provider ) {
			case 'openai':
				// The model list comes from OpenAI itself: a refused key gives no live list.
				$catalog = $this->model_catalog( $provider, true );
				if ( empty( $catalog['live'] ) ) {
					return new WP_Error( 'connection_failed', __( 'Connection failed.', 'neoadaptive-ai-support' ) );
				}
				$models = $this->get_models( $provider );
				return is_wp_error( $models ) ? $models : count( $models );

			case 'gemini':
				$result = $this->gemini_complete( $test_config, $test_system, $test_message );
				return is_wp_error( $result ) ? $result : count( $this->get_models( $provider ) );

			case 'deepseek':
				$result = $this->openai_complete( $test_config, $test_system, $test_message );
				return is_wp_error( $result ) ? $result : count( $this->get_models( $provider ) );

			case self::WP_AI:
				$result = $this->wp_ai_complete( $test_config, $test_system, $test_message );
				return is_wp_error( $result ) ? $result : count( self::wp_ai_connected() );

			default:
				return new WP_Error( 'unknown_provider', __( 'Unknown AI provider.', 'neoadaptive-ai-support' ) );
		}
	}

	/**
	 * Account balance of one provider.
	 *
	 * @param string $provider Provider slug.
	 * @param string $key      API key.
	 * @return array|WP_Error
	 */
	protected function fetch_balance( $provider, $key ) {
		switch ( $provider ) {
			case 'openai':
				return $this->fetch_openai_balance( $key );
			case 'deepseek':
				return $this->fetch_deepseek_balance( $key );
			case 'gemini':
				return $this->fetch_gemini_balance( $key );
		}
		/* translators: %s: provider name. */
		return new WP_Error( 'unsupported', sprintf( __( 'Balance lookup is not supported by %s.', 'neoadaptive-ai-support' ), $provider ) );
	}

	/**
	 * Sends one request to a provider.
	 *
	 * @param string $provider      Provider slug.
	 * @param array  $config        Settings from get_provider_config().
	 * @param string $system_prompt System prompt.
	 * @param array  $messages      Conversation messages.
	 * @return string|WP_Error
	 */
	protected function dispatch( $provider, $config, $system_prompt, $messages ) {
		switch ( $provider ) {
			case 'openai':
			case 'deepseek': // DeepSeek speaks the OpenAI form.
				return $this->openai_complete( $config, $system_prompt, $messages );

			case 'gemini':
				return $this->gemini_complete( $config, $system_prompt, $messages );

			case self::WP_AI:
				return $this->wp_ai_complete( $config, $system_prompt, $messages );

			default:
				return new WP_Error( 'unknown_provider', __( 'Unknown AI provider.', 'neoadaptive-ai-support' ) );
		}
	}

	/**
	 * Request settings of "WordPress AI".
	 *
	 * @param string $model Model to use instead of the saved one ('' for the saved one).
	 * @return array|WP_Error
	 */
	protected function wp_ai_config( $model = '' ) {
		if ( ! self::wp_ai_available() ) {
			return new WP_Error( 'no_wp_ai', __( 'WordPress AI needs WordPress 7.0 or later with AI allowed on this site.', 'neoadaptive-ai-support' ) );
		}
		$connected = self::wp_ai_connected();
		if ( ! $connected ) {
			return new WP_Error( 'no_api_key', __( 'No AI provider is connected in WordPress yet. In Settings > Connectors, install a provider and add its API key.', 'neoadaptive-ai-support' ) );
		}
		$model = '' !== (string) $model ? (string) $model : (string) $this->get_model_for_provider( self::WP_AI );
		if ( ! isset( $connected[ $model ] ) ) {
			$model = 'auto'; // A provider that is no longer connected: let WordPress choose.
		}
		return array(
			'key'         => 'wordpress', // No key here: WordPress holds them.
			'model'       => $model,
			'temperature' => (float) get_option( 'ecomai_temperature', 0.7 ),
			'max_tokens'  => absint( get_option( 'ecomai_max_tokens', 1024 ) ),
			'timeout'     => absint( get_option( 'ecomai_timeout', 30 ) ),
		);
	}

	/**
	 * One answer through WordPress's AI client (WordPress 7.0+).
	 *
	 * @param array  $config  Settings from wp_ai_config().
	 * @param string $system  System prompt.
	 * @param array  $history Messages ({ role, content }), the visitor's message last.
	 * @return string|WP_Error
	 */
	protected function wp_ai_complete( $config, $system, $history ) {
		if ( ! self::wp_ai_available() ) {
			return new WP_Error( 'no_wp_ai', __( 'WordPress AI is not available on this site.', 'neoadaptive-ai-support' ) );
		}
		$turns = array();
		foreach ( (array) $history as $m ) {
			$text = is_array( $m ) ? trim( (string) ( $m['content'] ?? '' ) ) : '';
			$role = is_array( $m ) ? (string) ( $m['role'] ?? '' ) : '';
			if ( '' === $text || ! in_array( $role, array( 'user', 'assistant', 'human' ), true ) ) {
				continue;
			}
			$turns[] = array( 'user' === $role ? 'user' : 'model', $text );
		}
		$last = array_pop( $turns );
		if ( ! $last || 'user' !== $last[0] ) {
			return new WP_Error( 'no_question', __( 'There is no question to answer.', 'neoadaptive-ai-support' ) );
		}
		try {
			$past = array();
			foreach ( $turns as $turn ) {
				$part   = new \WordPress\AiClient\Messages\DTO\MessagePart( $turn[1] );
				$past[] = 'user' === $turn[0]
					? new \WordPress\AiClient\Messages\DTO\UserMessage( array( $part ) )
					: new \WordPress\AiClient\Messages\DTO\ModelMessage( array( $part ) );
			}
			// WordPress chooses the model: no temperature (several current models refuse one), and room
			// for a whole answer even when a test asks for a tiny one (thinking models use part of it).
			$prompt = wp_ai_client_prompt( $last[1] )
				->using_system_instruction( (string) $system )
				->using_max_tokens( max( 1024, (int) ( $config['max_tokens'] ?? 1024 ) ) );
			if ( $past ) {
				$prompt = $prompt->with_history( ...$past );
			}
			$chosen = (string) ( $config['model'] ?? 'auto' );
			if ( '' !== $chosen && 'auto' !== $chosen ) {
				$prompt = $prompt->using_provider( $chosen );
			}
			$result = $prompt->generate_text_result();
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$text  = (string) $result->toText();
			$usage = $result->getTokenUsage();
			$used  = (string) $result->getProviderMetadata()->getId();
			self::record_usage( 'google' === $used ? 'gemini' : $used, (string) $result->getModelMetadata()->getId(), (int) $usage->getPromptTokens(), (int) $usage->getCompletionTokens() );
			ecomai_log( '[ECOMAI API] WordPress AI answered through "' . $used . '" (' . $result->getModelMetadata()->getId() . ').' );
			return $text;
		} catch ( \Throwable $e ) {
			return new WP_Error( 'wp_ai_error', sprintf(
				/* translators: %s: error message */
				__( 'WordPress AI failed: %s', 'neoadaptive-ai-support' ),
				$e->getMessage()
			) );
		}
	}

	/**
	 * Returns the stored model for a given provider.
	 *
	 * @param string $provider Provider slug.
	 * @return string
	 */
	protected function get_model_for_provider( $provider ) {
		return (string) get_option( 'ecomai_model', '' );
	}

	/**
	 * Fetches available models from the configured provider's API.
	 *
	 * @param string $provider Provider slug.
	 * @return array|WP_Error
	 */
	public function get_models( $provider = '' ) {
		$provider = $provider ?: $this->usable_provider( get_option( 'ecomai_provider', 'openai' ) );
		$config   = $this->get_provider_config( $provider );

		if ( is_wp_error( $config ) ) {
			return $config;
		}

		if ( self::WP_AI === $provider ) {
			$rows = array( array( 'id' => 'auto', 'name' => __( 'Automatic (the first connected provider)', 'neoadaptive-ai-support' ), 'ends' => '' ) );
			foreach ( self::wp_ai_connected() as $id => $name ) {
				$rows[] = array( 'id' => $id, 'name' => $name, 'ends' => '' );
			}
			return $rows;
		}
		$catalog = $this->model_catalog( $provider );
		$rows    = array();
		foreach ( $catalog['models'] as $id => $entry ) {
			$rows[] = self::model_row( $id, $entry );
		}
		// A model that is saved here but hidden from the list (a dated snapshot, for instance)
		// stays selectable, so opening the page never changes the setting by itself.
		foreach ( $this->saved_model_slots() as $slot ) {
			if ( $slot['provider'] === $provider && '' !== $slot['model'] && ! isset( $catalog['models'][ $slot['model'] ] ) && in_array( $slot['model'], $catalog['all'], true ) ) {
				$rows[] = self::model_row( $slot['model'], array() );
			}
		}
		return $rows;
	}

	/**
	 * One line of a model list as the admin screens read it.
	 *
	 * @param string $id    Model id.
	 * @param array  $entry Catalogue entry.
	 * @return array
	 */
	public static function model_row( $id, $entry ) {
		$name = (string) ( $entry['name'] ?? $id );
		$ends = (string) ( $entry['ends'] ?? '' );
		if ( '' !== $ends ) {
			/* translators: 1: model name, 2: date */
			$name = sprintf( __( '%1$s (ends %2$s)', 'neoadaptive-ai-support' ), $name, date_i18n( get_option( 'date_format' ), strtotime( $ends ) ) );
		}
		return array( 'id' => (string) $id, 'name' => $name, 'ends' => $ends );
	}

	// -------------------------------------------------------------------------
	// Model catalogue: what each provider offers today
	// -------------------------------------------------------------------------

	/**
	 * The models a provider offers to this site's key, asked from the provider itself.
	 *
	 * Providers add, rename and retire models several times a year, so a list written in the
	 * plugin is wrong within months. The answer is kept for 12 hours; without a key, or when
	 * the provider cannot be reached, the built-in list is used and "live" is false.
	 *
	 * @param string $provider Provider slug.
	 * @param bool   $force    Ask the provider again now.
	 * @return array { live: bool, models: array<string,array>, all: string[], at: int }
	 *               A model entry: { name, images, pdfs, ends (Y-m-d or ''), effort }.
	 */
	public function model_catalog( $provider, $force = false ) {
		$provider = sanitize_key( (string) $provider );
		$cache    = 'ecomai_model_catalog_' . $provider;
		$hit      = get_transient( $cache );
		if ( ! $force && is_array( $hit ) && isset( $hit['models'], $hit['all'] ) ) {
			return $hit;
		}
		$key  = (string) $this->get_api_key( $provider );
		$live = '' !== $key ? $this->fetch_model_catalog( $provider, $key ) : null;
		if ( is_array( $live ) && ! empty( $live['models'] ) ) {
			$out = array(
				'live'   => true,
				'models' => $live['models'],
				'all'    => array_values( array_unique( array_merge( array_map( 'strval', array_keys( $live['models'] ) ), array_map( 'strval', (array) ( $live['all'] ?? array() ) ) ) ) ),
				'at'     => time(),
			);
			set_transient( $cache, $out, 12 * HOUR_IN_SECONDS );
			return $out;
		}
		$out = array( 'live' => false, 'models' => $this->builtin_model_catalog( $provider ), 'all' => array(), 'at' => time() );
		set_transient( $cache, $out, 10 * MINUTE_IN_SECONDS ); // Do not ask again on every page.
		return $out;
	}

	/**
	 * Forgets the kept model lists (after a key change, for instance).
	 *
	 * @param string $provider Provider slug, or '' for all of them.
	 * @return void
	 */
	public static function forget_model_catalog( $provider = '' ) {
		foreach ( $provider ? array( $provider ) : self::providers() as $slug ) {
			delete_transient( 'ecomai_model_catalog_' . sanitize_key( $slug ) );
			delete_transient( 'ecomai_ce_models_' . sanitize_key( $slug ) );
		}
	}

	/**
	 * Reads a provider's JSON answer to a "list models" request.
	 *
	 * @param string $url     Address.
	 * @param array  $headers Request headers.
	 * @return array|null Decoded answer, or null when the provider refused or could not be reached.
	 */
	protected function fetch_json( $url, $headers ) {
		$response = wp_remote_get( $url, array( 'headers' => $headers, 'timeout' => 12 ) );
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * A provider's date, whatever its form, as Y-m-d ('' when there is none).
	 *
	 * @param mixed $value Timestamp or date text.
	 * @return string
	 */
	protected static function catalog_date( $value ) {
		if ( empty( $value ) ) {
			return '';
		}
		$time = is_numeric( $value ) ? (int) $value : strtotime( (string) $value );
		return $time ? gmdate( 'Y-m-d', $time ) : '';
	}

	/**
	 * Asks one provider (OpenAI, Google Gemini or DeepSeek) for its models.
	 *
	 * @param string $provider Provider slug.
	 * @param string $key      API key.
	 * @return array|null { models, all } or null when the list could not be read.
	 */
	protected function fetch_model_catalog( $provider, $key ) {
		if ( 'gemini' === $provider ) {
			delete_transient( 'ecomai_gemini_models' );
			$models = array();
			foreach ( self::gemini_live_models( true ) as $id => $label ) {
				$models[ $id ] = array( 'name' => $label, 'ends' => '' );
			}
			// The built-in list comes back when Google could not be asked: that is not a live answer.
			return false === get_transient( 'ecomai_gemini_live' ) ? null : array( 'models' => $models, 'all' => array_keys( $models ) );
		}
		if ( 'deepseek' === $provider ) {
			$data   = $this->fetch_json( 'https://api.deepseek.com/models', array( 'Authorization' => 'Bearer ' . $key ) );
			$models = array();
			foreach ( (array) ( $data['data'] ?? array() ) as $model ) {
				$id = (string) ( $model['id'] ?? '' );
				if ( '' === $id ) {
					continue;
				}
				$models[ $id ] = array(
					'name'   => sanitize_text_field( (string) ( $model['name'] ?? $id ) ),
					'ends'   => self::catalog_date( $model['shutdown_date'] ?? ( $model['deprecation'] ?? '' ) ),
				);
			}
			return $models ? array( 'models' => $models, 'all' => array_keys( $models ) ) : null;
		}
		if ( 'openai' !== $provider ) {
			return null;
		}
		$data = $this->fetch_json( 'https://api.openai.com/v1/models', array( 'Authorization' => 'Bearer ' . $key ) );
		if ( empty( $data['data'] ) || ! is_array( $data['data'] ) ) {
			return null;
		}
		$models = array();
		$all    = array();
		foreach ( $data['data'] as $model ) {
			$id = (string) ( $model['id'] ?? '' );
			if ( '' === $id ) {
				continue;
			}
			$all[] = $id;
			// Only the models that hold a written conversation; dated copies of a model are
			// left out of the list (the plain name always points at the current copy).
			if ( ! preg_match( '/^(gpt-|o\d|chatgpt-)/', $id ) || preg_match( '/audio|realtime|tts|transcribe|image|search|instruct|embedding|moderation|codex|live|-\d{4}-\d{2}-\d{2}$/', $id ) ) {
				continue;
			}
			$models[ $id ] = array(
				'name'   => $id,
				'ends'   => self::catalog_date( $model['shutdown_date'] ?? '' ),
				'at'     => (int) ( $model['created'] ?? 0 ),
			);
		}
		// Newest first; a model with an announced end goes below the ones without.
		uasort(
			$models,
			function ( $a, $b ) {
				return array( '' !== $a['ends'] ? 1 : 0, -$a['at'] ) <=> array( '' !== $b['ends'] ? 1 : 0, -$b['at'] );
			}
		);
		return array( 'models' => $models, 'all' => $all );
	}

	/**
	 * The list used while the provider's own list cannot be read.
	 *
	 * @param string $provider Provider slug.
	 * @return array<string,array>
	 */
	protected function builtin_model_catalog( $provider ) {
		$out = array();
		foreach ( 'openai' === $provider ? self::default_openai_models() : $this->listed_models( $provider ) as $row ) {
			$out[ (string) $row['id'] ] = array( 'name' => (string) $row['name'], 'ends' => '' );
		}
		return $out;
	}

	/**
	 * The model used when none is chosen, or when the chosen one is gone: the usual default
	 * while the provider still lists it, otherwise the first model of the provider's list.
	 *
	 * @param string $provider Provider slug.
	 * @return string
	 */
	public function preferred_model( $provider ) {
		$rules   = $this->model_rules();
		$default = (string) ( $rules['defaults'][ $provider ] ?? '' );
		$hit     = get_transient( 'ecomai_model_catalog_' . sanitize_key( (string) $provider ) ); // Never a network call here: this runs while a customer waits.
		if ( is_array( $hit ) && ! empty( $hit['live'] ) && ! empty( $hit['models'] ) && ! in_array( $default, (array) $hit['all'], true ) ) {
			return (string) array_key_first( $hit['models'] );
		}
		return $default;
	}

	// -------------------------------------------------------------------------
	// Model health: is a chosen model retired, ending, or no longer listed?
	// -------------------------------------------------------------------------

	/**
	 * Every place where a model is chosen in the settings.
	 *
	 * @return array[] Rows of { slot, provider, model, label, page (admin page slug) }.
	 */
	public function saved_model_slots() {
		$main = $this->usable_provider( (string) get_option( 'ecomai_provider', 'openai' ) );
		return array(
			array(
				'slot'     => 'chat',
				'provider' => $main,
				'model'    => (string) get_option( 'ecomai_model', '' ),
				'label'    => __( 'Chat', 'neoadaptive-ai-support' ),
				'page'     => 'ecomai-settings-api',
			),
		);
	}

	/**
	 * Whether a provider's refusal means "this model can no longer be used".
	 *
	 * @param mixed $error A WP_Error from a provider call.
	 * @return bool
	 */
	public static function model_gone( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return false;
		}
		$message = $error->get_error_message();
		if ( preg_match( '/model_not_found|invalid model|unknown model|no longer available|is not found for API version|not supported for generateContent|has been (?:deprecated|retired|decommissioned|shut ?down)|model.{0,80}(?:does not exist|not exist|was not found|not found|deprecated|retired|decommissioned)/i', $message ) ) {
			return true;
		}
		/**
		 * Recognises the "model gone" answer of a provider added through `ecomai_ai_providers`.
		 *
		 * @param bool     $gone  False here: the message did not say so.
		 * @param WP_Error $error The provider's refusal.
		 */
		return (bool) apply_filters( 'ecomai_ai_model_gone', false, $error );
	}

	/**
	 * Remembers, for the shop owner, that a refused model was replaced on the fly.
	 *
	 * @param string   $provider Provider slug.
	 * @param string   $model    Model that was refused.
	 * @param string   $by       Model that answered instead.
	 * @param WP_Error $error    The provider's message.
	 * @return void
	 */
	public static function note_model_replaced( $provider, $model, $by, $error ) {
		$notes = get_option( 'ecomai_model_replaced', array() );
		$notes = is_array( $notes ) && ! isset( $notes['provider'] ) ? $notes : array(); // The first form held one note only.
		$notes[ $provider . '|' . $model ] = array(
			'provider' => sanitize_key( $provider ),
			'model'    => sanitize_text_field( (string) $model ),
			'by'       => sanitize_text_field( (string) $by ),
			'error'    => sanitize_text_field( is_wp_error( $error ) ? $error->get_error_message() : (string) $error ),
			'at'       => time(),
		);
		update_option( 'ecomai_model_replaced', array_slice( $notes, -12, null, true ), false );
		self::forget_model_catalog( $provider );
		delete_option( 'ecomai_model_health' ); // Worked out again on the next admin page.
		ecomai_log( '[ECOMAI API] ' . $provider . ' model "' . $model . '" is no longer available; "' . $by . '" was used instead.' );
	}

	/**
	 * The chosen models that need the shop owner's attention.
	 *
	 * Three cases: "replaced" (the provider refused the model and another one answered),
	 * "ended"/"ending" (the provider gave an end date), "unlisted" (the provider no longer
	 * lists the model; it may still answer for a while).
	 *
	 * @param bool $refresh Ask the providers again now.
	 * @return array[] Rows of { slot, provider, model, level, ends, by }.
	 */
	public function model_health( $refresh = false ) {
		$notes = get_option( 'ecomai_model_replaced', array() );
		$notes = is_array( $notes ) && ! isset( $notes['provider'] ) ? $notes : array();
		$kept  = array();
		$items = array();
		foreach ( $this->saved_model_slots() as $slot ) {
			if ( '' === $slot['model'] || '' === (string) $this->get_api_key( $slot['provider'] ) ) {
				continue;
			}
			$row = $slot + array( 'level' => '', 'ends' => '', 'by' => '' );
			$key = $slot['provider'] . '|' . $slot['model'];
			if ( isset( $notes[ $key ] ) ) {
				$kept[ $key ] = $notes[ $key ];
				$row['level'] = 'replaced';
				$row['by']    = (string) $notes[ $key ]['by'];
				$items[]      = $row;
				continue;
			}
			$catalog = $this->model_catalog( $slot['provider'], $refresh );
			if ( empty( $catalog['live'] ) ) {
				continue; // Without the provider's own list nothing can be said.
			}
			$ends = (string) ( $catalog['models'][ $slot['model'] ]['ends'] ?? '' );
			if ( '' !== $ends ) {
				$row['level'] = $ends <= gmdate( 'Y-m-d' ) ? 'ended' : 'ending';
				$row['ends']  = $ends;
			} elseif ( ! self::model_is_listed( $slot['model'], $catalog['all'] ) ) {
				$row['level'] = 'unlisted';
			}
			if ( '' !== $row['level'] ) {
				$items[] = $row;
			}
		}
		if ( $kept !== $notes ) {
			update_option( 'ecomai_model_replaced', $kept, false ); // Notes about models no longer chosen are dropped.
		}
		update_option( 'ecomai_model_health', array( 'at' => time(), 'items' => $items ), false );
		return $items;
	}

	/**
	 * Whether a provider's list holds a model, under its own name or as a dated copy of it
	 * ("gpt-4o" is listed as "gpt-4o-2024-08-06").
	 *
	 * @param string   $model Model id.
	 * @param string[] $all   Every id and alias the provider returned.
	 * @return bool
	 */
	public static function model_is_listed( $model, $all ) {
		if ( in_array( $model, (array) $all, true ) ) {
			return true;
		}
		foreach ( (array) $all as $id ) {
			if ( 0 === strpos( (string) $id, $model . '-' ) && preg_match( '/^-?\d{4}-?\d{2}-?\d{2}$/', substr( (string) $id, strlen( $model ) + 1 ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The last worked-out model health, without any network call.
	 *
	 * @return array|null { at, items } or null when it has to be worked out.
	 */
	public static function stored_model_health() {
		$stored = get_option( 'ecomai_model_health', null );
		return is_array( $stored ) && isset( $stored['items'], $stored['at'] ) && $stored['at'] > time() - 2 * DAY_IN_SECONDS ? $stored : null;
	}

	/**
	 * Tests API connectivity and returns status info.
	 *
	 * @param string $provider Provider slug.
	 * @return array|WP_Error Array with 'connected', 'latency_ms', 'model_count'.
	 */
	public function test_connection( $provider = '' ) {
		$provider = $provider ?: $this->usable_provider( get_option( 'ecomai_provider', 'openai' ) );
		$start    = microtime( true );

		// First verify the API key exists.
		$config = $this->get_provider_config( $provider );
		if ( is_wp_error( $config ) ) {
			return $config;
		}

		// Verify the API key was actually decrypted (not empty).
		if ( empty( $config['key'] ) ) {
			return new WP_Error( 'empty_key', sprintf(
				/* translators: %s: provider name */
				__( 'API key for "%s" could not be decrypted. Please re-save it.', 'neoadaptive-ai-support' ),
				$provider
			) );
		}

		// Test connectivity by sending a minimal request to the provider.
		// OpenAI can use its lightweight models list endpoint; others send a tiny completion.
		$test_system  = 'Respond with only the word: OK';
		$test_message = array( array( 'role' => 'user', 'content' => 'Say OK' ) );

		// Override max_tokens to 5 for the test so it's fast and cheap.
		$test_config               = $config;
		$test_config['max_tokens'] = 5;

		try {
			$model_count = $this->test_provider( $provider, $test_config, $test_system, $test_message );
			if ( is_wp_error( $model_count ) ) {
				return $model_count;
			}
		} catch ( \Exception $e ) {
			return new WP_Error( 'test_exception', sprintf(
				/* translators: %s: error message */
				__( 'Test failed with exception: %s', 'neoadaptive-ai-support' ),
				$e->getMessage()
			) );
		} catch ( \Error $e ) {
			return new WP_Error( 'test_error', sprintf(
				/* translators: %s: error message */
				__( 'Test failed with error: %s', 'neoadaptive-ai-support' ),
				$e->getMessage()
			) );
		}

		$latency = round( ( microtime( true ) - $start ) * 1000 );

		return array(
			'connected'   => true,
			'latency_ms'  => $latency,
			'model_count' => $model_count,
			'provider'    => $provider,
		);
	}

	/**
	 * Fetches account balance / credit for the given provider.
	 *
	 * Not all providers expose a balance endpoint. Returns a normalized array
	 * or WP_Error when unsupported / unreachable.
	 *
	 * @param string $provider Provider slug.
	 * @param bool   $force    If true, skip cached value.
	 * @return array|WP_Error {
	 *     @type string $currency         ISO-4217 (e.g. "USD", "CNY").
	 *     @type float  $total_balance    Total remaining credit.
	 *     @type float  $granted_balance  Promotional credit granted by the provider.
	 *     @type float  $topped_up_balance Paid credit.
	 *     @type bool   $is_available     Whether the account is currently usable.
	 *     @type string $fetched_at       ISO-8601 timestamp.
	 * }
	 */
	public function get_balance( $provider = '', $force = false ) {
		$provider = $provider ?: $this->usable_provider( get_option( 'ecomai_provider', 'openai' ) );
		$key      = $this->get_api_key( $provider );

		if ( empty( $key ) ) {
			return new WP_Error( 'no_api_key', __( 'No API key saved for this provider.', 'neoadaptive-ai-support' ) );
		}

		// Cache balance responses for 5 minutes to avoid excessive API calls.
		$cache_key = 'ecomai_balance_' . md5( $provider . ':' . substr( $key, -8 ) );
		if ( ! $force ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				$cached['from_cache'] = true;
				return $cached;
			}
		}

		$result = $this->fetch_balance( $provider, $key );

		if ( ! is_wp_error( $result ) && is_array( $result ) ) {
			$result['fetched_at'] = gmdate( 'c' );
			set_transient( $cache_key, $result, 5 * MINUTE_IN_SECONDS );
		}

		return $result;
	}

	/**
	 * Calls OpenAI's legacy billing credit-grants endpoint (when available).
	 *
	 * @param string $key Bearer token.
	 * @return array|WP_Error
	 */
	protected function fetch_openai_balance( $key ) {
		$response = wp_remote_get( 'https://api.openai.com/v1/dashboard/billing/credit_grants', array(
			'headers' => array(
				'Authorization' => 'Bearer ' . $key,
				'Accept'        => 'application/json',
			),
			'timeout' => 15,
		) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );
		$json = json_decode( $body, true );

		// Modern OpenAI projects return 401/404 here — just surface "unsupported".
		if ( $code !== 200 || ! is_array( $json ) ) {
			return new WP_Error( 'unsupported', __( 'OpenAI does not expose balance for this account type.', 'neoadaptive-ai-support' ) );
		}

		$available = isset( $json['total_available'] ) ? (float) $json['total_available'] : 0;
		$granted   = isset( $json['total_granted'] ) ? (float) $json['total_granted'] : 0;
		$used      = isset( $json['total_used'] ) ? (float) $json['total_used'] : 0;

		return array(
			'currency'          => 'USD',
			'total_balance'     => $available,
			'granted_balance'   => $granted,
			'topped_up_balance' => max( 0, $granted - $used - $available ),
			'is_available'      => $available > 0,
			'from_cache'        => false,
		);
	}

	/**
	 * Returns provider configuration (endpoint, key, model, etc.).
	 *
	 * @param string $provider Provider slug.
	 * @param string $model    Model to use instead of the saved one ('' for the saved one). It
	 *                         still goes through the checks below.
	 * @return array|WP_Error
	 */
	public function get_provider_config( $provider, $model = '' ) {
		if ( self::WP_AI === $provider ) {
			return $this->wp_ai_config( $model );
		}
		$key = $this->get_api_key( $provider );

		if ( empty( $key ) ) {
			return new WP_Error( 'no_api_key', sprintf(
				/* translators: %s: provider name */
				__( 'API key for provider "%s" is not configured.', 'neoadaptive-ai-support' ),
				$provider
			) );
		}

		$model   = '' !== (string) $model ? (string) $model : $this->get_model_for_provider( $provider );
		$timeout = absint( get_option( 'ecomai_timeout', 30 ) );
		$temp    = (float) get_option( 'ecomai_temperature', 0.7 );
		$tokens  = absint( get_option( 'ecomai_max_tokens', 1024 ) );

		$rules             = $this->model_rules();
		$provider_defaults = $rules['defaults'];
		$provider_prefixes = $rules['prefixes'];
		if ( isset( $provider_prefixes[ $provider ] ) && ! empty( $model ) ) {
			$valid = false;
			foreach ( $provider_prefixes[ $provider ] as $prefix ) {
				if ( strpos( $model, $prefix ) === 0 ) {
					$valid = true;
					break;
				}
			}
			if ( ! $valid ) {
				$model = $provider_defaults[ $provider ];
			}
		}

		// Deny-list non-Chat-Completions OpenAI models. The
		// previous prefix-only check correctly rejected cross-provider
		// mismatches (another provider's model saved while provider=openai), but a
		// model like `gpt-realtime-mini-2025-12-15` starts with `gpt-`
		// and passes the prefix check — yet it's a Realtime API model
		// only, NOT compatible with /v1/chat/completions. OpenAI returns
		// a "model not supported" error and the customer sees a generic
		// "AI provider error" with no actionable signal.
		//
		// Patterns rejected (substring matches anywhere in the model
		// name, not just prefix): realtime / whisper / tts- / dall-e /
		// text-embedding / omni-moderation / gpt-image / image-1.
		// When matched, falls back to the provider's Chat-Completions
		// default. The deny-list lives only on the
		// 'openai' branch because it's the only provider with multiple
		// prefix-compatible product families on completely different
		// endpoints — the other providers keep
		// chat completions on the same endpoint as their other models.
		if ( 'openai' === $provider && ! empty( $model ) ) {
			$openai_non_chat_patterns = array(
				'realtime',
				'whisper',
				'tts-',
				'dall-e',
				'text-embedding',
				'omni-moderation',
				'gpt-image',
				'image-1',
			);
			foreach ( $openai_non_chat_patterns as $pat ) {
				if ( false !== stripos( $model, $pat ) ) {
					ecomai_log( '[ECOMAI API] OpenAI model "' . $model . '" matched non-Chat-Completions pattern "' . $pat . '" — falling back to default "' . $provider_defaults['openai'] . '" so /v1/chat/completions accepts the request.' );
					$model = $provider_defaults['openai'];
					break;
				}
			}
		}

		$config = $this->build_provider_config( $provider, $key, $model, $temp, $tokens, $timeout, $provider_defaults );
		if ( is_array( $config ) && empty( $config['provider'] ) ) {
			$config['provider'] = $provider; // Used to price what each request cost.
		}
		return $config;
	}

	/**
	 * Default model and accepted model-name prefixes, per provider.
	 *
	 * @return array { defaults: array, prefixes: array }
	 */
	protected function model_rules() {
		return array(
			'defaults' => self::BUILT_IN_DEFAULT_MODELS,
			'prefixes' => array(
				'openai'   => array( 'gpt-', 'o1-', 'o3-', 'o4-', 'text-', 'babbage', 'davinci' ),
				'gemini'   => array( 'gemini' ),
				'deepseek' => array( 'deepseek' ),
			),
		);
	}

	/**
	 * Request settings of one provider (OpenAI, Google Gemini, DeepSeek).
	 *
	 * @param string $provider          Provider slug.
	 * @param string $key               API key.
	 * @param string $model             Model id (may be empty).
	 * @param float  $temp              Temperature.
	 * @param int    $tokens            Maximum tokens of the answer.
	 * @param int    $timeout           Request timeout in seconds.
	 * @param array  $provider_defaults Default model per provider.
	 * @return array|WP_Error
	 */
	protected function build_provider_config( $provider, $key, $model, $temp, $tokens, $timeout, $provider_defaults ) {
		switch ( $provider ) {
			case 'openai':
				return array(
					'endpoint'    => 'https://api.openai.com/v1/chat/completions',
					'key'         => $key,
					// When no model is saved, use the default chosen above.
					'model'       => $model ?: $provider_defaults['openai'],
					'temperature' => $temp,
					'max_tokens'  => $tokens,
					'timeout'     => $timeout,
					'headers'     => array(
						'Authorization' => 'Bearer ' . $key,
						'Content-Type'  => 'application/json',
					),
				);

			case 'gemini':
				$model = $model ?: self::GEMINI_DEFAULT;
				return array(
					// The key travels in a header, never in the address (addresses end up in server and proxy logs).
					'endpoint'    => 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode( $model ) . ':generateContent',
					'key'         => $key,
					'model'       => $model,
					'temperature' => $temp,
					'max_tokens'  => $tokens,
					'timeout'     => $timeout,
					'headers'     => array(
						'Content-Type'   => 'application/json',
						'x-goog-api-key' => $key,
					),
				);

			case 'deepseek':
				return array(
					'endpoint'    => 'https://api.deepseek.com/v1/chat/completions',
					'key'         => $key,
					'model'       => $model ?: self::BUILT_IN_DEFAULT_MODELS['deepseek'],
					'temperature' => $temp,
					'max_tokens'  => $tokens,
					'timeout'     => $timeout,
					'headers'     => array(
						'Authorization' => 'Bearer ' . $key,
						'Content-Type'  => 'application/json',
					),
				);

			default:
				return new WP_Error( 'unknown_provider', __( 'Unknown AI provider.', 'neoadaptive-ai-support' ) );
		}
	}

	/**
	 * Saves an API key (encrypted) for a provider.
	 *
	 * @param string $provider Provider slug.
	 * @param string $key      Plain-text API key.
	 */
	public function save_api_key( $provider, $key ) {
		$encrypted = $this->encrypt( $key );
		update_option( self::KEY_OPTION_PREFIX . $provider, $encrypted );
	}

	/**
	 * Retrieves and decrypts an API key for a provider.
	 *
	 * @param string $provider Provider slug.
	 * @return string
	 */
	public function get_api_key( $provider ) {
		$own = $this->get_own_api_key( $provider );
		return '' !== (string) $own ? $own : self::connector_api_key( $provider );
	}

	/**
	 * Key saved in this plugin's settings only (not the one of WordPress Connectors).
	 *
	 * @param string $provider Provider slug.
	 * @return string
	 */
	public function get_own_api_key( $provider ) {
		$stored = get_option( self::KEY_OPTION_PREFIX . $provider, '' );
		if ( empty( $stored ) ) {
			return '';
		}
		return (string) $this->decrypt( $stored );
	}

	/**
	 * Where the key of a provider comes from.
	 *
	 * @param string $provider Provider slug.
	 * @return string 'plugin', 'connectors' (WordPress Settings > Connectors) or '' (none).
	 */
	public function api_key_source( $provider ) {
		if ( self::WP_AI === $provider ) {
			return self::wp_ai_connected() ? 'connectors' : '';
		}
		if ( '' !== $this->get_own_api_key( $provider ) ) {
			return 'plugin';
		}
		return '' !== self::connector_api_key( $provider ) ? 'connectors' : '';
	}

	/**
	 * Whether the assistant can call a provider (a key, or providers connected in WordPress).
	 *
	 * @param string $provider Provider slug.
	 * @return bool
	 */
	public function has_credentials( $provider ) {
		return '' !== $this->api_key_source( $provider );
	}

	// -------------------------------------------------------------------------
	// OpenAI
	// -------------------------------------------------------------------------

	/**
	 * Performs a non-streaming OpenAI completion.
	 *
	 * @param array  $config  Provider config.
	 * @param string $system  System prompt.
	 * @param array  $history Message history.
	 * @return string|WP_Error
	 */
	protected function openai_complete( $config, $system, $history, $attempt = 1 ) {
		// log the final model being sent to /v1/chat/completions
		// so admins debugging "AI provider error" can grep debug.log and
		// confirm what's actually being requested. Pre-v2.8.85 the only
		// trace was the deny-list log line (which only fires WHEN the
		// substitution happens). With this line, every chat completion
		// request is traceable end-to-end.
		ecomai_log( '[ECOMAI API] OpenAI chat completion outgoing — model="' . $config['model'] . '"' );

		$body     = $this->openai_body( $config, $system, $history );
		$response = wp_remote_post( $config['endpoint'], array(
			'headers' => $config['headers'],
			'body'    => wp_json_encode( $body ),
			'timeout' => $config['timeout'],
		) );

		if ( is_wp_error( $response ) ) {
			ecomai_log( '[ECOMAI API] OpenAI chat completion HTTP-layer failure (model="' . $config['model'] . '"): ' . $response->get_error_message() );
			return new WP_Error( 'http_error', sprintf( 'HTTP request failed: %s', $response->get_error_message() ) );
		}

		$code     = wp_remote_retrieve_response_code( $response );
		$raw_body = wp_remote_retrieve_body( $response );
		$data     = json_decode( $raw_body, true );

		if ( $code !== 200 ) {
			$msg = $data['error']['message'] ?? sprintf( 'API returned HTTP %d: %s', $code, substr( $raw_body, 0, 200 ) );
			// A newer model that names a setting differently: learn it and ask once more.
			if ( $attempt < 5 && $this->learn_openai_style( $config, (string) $msg ) ) {
				return $this->openai_complete( $config, $system, $history, $attempt + 1 );
			}
			ecomai_log( '[ECOMAI API] OpenAI chat completion REJECTED HTTP ' . $code . ' (model="' . $config['model'] . '"): ' . substr( $msg, 0, 300 ) );
			return new WP_Error( 'api_error', $msg, array( 'status' => $code ) );
		}

		$usage = (array) ( $data['usage'] ?? array() );
		self::record_usage( (string) ( $config['provider'] ?? 'openai' ), (string) $config['model'], (int) ( $usage['prompt_tokens'] ?? 0 ), (int) ( $usage['completion_tokens'] ?? 0 ), (int) ( $usage['prompt_tokens_details']['cached_tokens'] ?? ( $usage['prompt_cache_hit_tokens'] ?? 0 ) ) );
		return $data['choices'][0]['message']['content'] ?? '';
	}

	/**
	 * How one model wants its request written. Newer models refuse "max_tokens" (they want
	 * "max_completion_tokens"), some refuse a temperature, and the ones that think before
	 * answering take a "reasoning_effort". OpenAI's current families are written that way
	 * from the first request; anything else is learned from the provider's refusal and
	 * remembered per model.
	 *
	 * @param array $config Provider config.
	 * @return array { limit: 'max_tokens'|'max_completion_tokens', temperature: bool, effort: ''|'none'|'low' }
	 */
	protected function openai_style( $config ) {
		$styles = get_option( 'ecomai_openai_styles', array() );
		$style  = is_array( $styles ) ? ( $styles[ md5( $config['endpoint'] . '|' . $config['model'] ) ] ?? array() ) : array();
		// OpenAI's own GPT-5 and later families, and its "o" models.
		$modern = false !== strpos( (string) $config['endpoint'], '://api.openai.com/' ) && 1 === preg_match( '/^(?:gpt-(?:[5-9]|\d\d)|o\d)/', (string) $config['model'] );
		$limit  = (string) ( $style['limit'] ?? ( $modern ? 'max_completion_tokens' : 'max_tokens' ) );
		$effort = (string) ( $style['effort'] ?? ( $modern ? 'none' : '' ) );
		return array(
			'limit'       => 'max_completion_tokens' === $limit ? 'max_completion_tokens' : 'max_tokens',
			'temperature' => isset( $style['temperature'] ) ? ! empty( $style['temperature'] ) : ! $modern,
			'effort'      => in_array( $effort, array( 'none', 'low' ), true ) ? $effort : '',
		);
	}

	/**
	 * Reads a refusal about a request setting and remembers the model's way.
	 *
	 * @param array  $config  Provider config.
	 * @param string $message The provider's refusal.
	 * @return bool True when something was learned and asking again makes sense.
	 */
	protected function learn_openai_style( $config, $message ) {
		$style = $this->openai_style( $config );
		if ( 'max_tokens' === $style['limit'] && false !== stripos( $message, 'max_completion_tokens' ) ) {
			$style['limit'] = 'max_completion_tokens';
		} elseif ( 'max_completion_tokens' === $style['limit'] && preg_match( '/max_completion_tokens.{0,80}(?:not supported|unsupported|unrecognized|unknown|not permitted|extra)|(?:unsupported|unrecognized|unknown|extra)[^.]{0,60}max_completion_tokens/i', $message ) ) {
			$style['limit'] = 'max_tokens';
		} elseif ( '' !== $style['effort'] && preg_match( '/reasoning[_. ]effort/i', $message ) ) {
			// "none" is refused by the models that always think: ask for the lowest level they take.
			$style['effort'] = 'none' === $style['effort'] && ! preg_match( '/reasoning[_. ]effort.{0,80}(?:unrecognized|unknown|not permitted|extra)|(?:unrecognized|unknown|extra)[^.]{0,60}reasoning[_. ]effort/i', $message ) ? 'low' : 'off';
		} elseif ( $style['temperature'] && preg_match( '/temperature.{0,120}(?:not supported|unsupported|does not support|only the default)|(?:unsupported|not supported).{0,60}temperature/i', $message ) ) {
			$style['temperature'] = false;
		} else {
			return false;
		}
		$styles = get_option( 'ecomai_openai_styles', array() );
		$styles = is_array( $styles ) ? $styles : array();
		$styles[ md5( $config['endpoint'] . '|' . $config['model'] ) ] = $style;
		update_option( 'ecomai_openai_styles', array_slice( $styles, -60, null, true ), false );
		return true;
	}

	/**
	 * The settings of an OpenAI-style request that depend on the model: the size of the
	 * answer under the name the model wants, and how much it may think first. A model that
	 * must think gets room for it on top of the answer, since its thinking counts against
	 * the limit.
	 *
	 * @param array $config Provider config.
	 * @param int   $tokens Size of the answer.
	 * @return array Request fields.
	 */
	protected function openai_limits( $config, $tokens ) {
		$style  = $this->openai_style( $config );
		$tokens = (int) $tokens;
		$fields = array();
		if ( '' !== $style['effort'] ) {
			$fields['reasoning_effort'] = $style['effort'];
			if ( 'none' !== $style['effort'] ) {
				$tokens = max( 2048, $tokens + 1024 );
			}
		}
		$fields[ $style['limit'] ] = $tokens;
		return $fields;
	}

	/**
	 * The request sent to an OpenAI-style address, written the way the model wants it.
	 *
	 * @param array  $config  Provider config.
	 * @param string $system  System prompt.
	 * @param array  $history Message history.
	 * @return array
	 */
	protected function openai_body( $config, $system, $history ) {
		$style = $this->openai_style( $config );
		$body  = array(
			'model'    => $config['model'],
			'messages' => array_merge( array( array( 'role' => 'system', 'content' => $system ) ), $history ),
		);
		if ( $style['temperature'] ) {
			$body['temperature'] = $config['temperature'];
		}
		return array_merge( $body, $this->openai_limits( $config, $config['max_tokens'] ) );
	}

	// -------------------------------------------------------------------------
	// DeepSeek and Google Gemini
	// -------------------------------------------------------------------------

	/**
	 * Calls DeepSeek's /user/balance endpoint.
	 *
	 * @param string $key Bearer token.
	 * @return array|WP_Error
	 */
	protected function fetch_deepseek_balance( $key ) {
		$response = wp_remote_get( 'https://api.deepseek.com/user/balance', array(
			'headers' => array(
				'Authorization' => 'Bearer ' . $key,
				'Accept'        => 'application/json',
			),
			'timeout' => 15,
		) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );
		$json = json_decode( $body, true );

		if ( $code !== 200 || ! is_array( $json ) ) {
			$msg = is_array( $json ) && ! empty( $json['error']['message'] )
				? $json['error']['message']
				: sprintf( /* translators: %d: number */ __( 'DeepSeek balance request failed (HTTP %d).', 'neoadaptive-ai-support' ), $code );
			return new WP_Error( 'balance_failed', $msg );
		}

		// Prefer USD balance_info; fall back to the first one (typically CNY).
		$infos = isset( $json['balance_infos'] ) && is_array( $json['balance_infos'] ) ? $json['balance_infos'] : array();
		$info  = null;
		foreach ( $infos as $candidate ) {
			if ( isset( $candidate['currency'] ) && strtoupper( $candidate['currency'] ) === 'USD' ) {
				$info = $candidate;
				break;
			}
		}
		if ( ! $info && ! empty( $infos ) ) {
			$info = $infos[0];
		}

		if ( ! $info ) {
			return new WP_Error( 'no_balance', __( 'DeepSeek returned no balance info.', 'neoadaptive-ai-support' ) );
		}

		return array(
			'currency'          => isset( $info['currency'] ) ? $info['currency'] : 'USD',
			'total_balance'     => isset( $info['total_balance'] ) ? (float) $info['total_balance'] : 0,
			'granted_balance'   => isset( $info['granted_balance'] ) ? (float) $info['granted_balance'] : 0,
			'topped_up_balance' => isset( $info['topped_up_balance'] ) ? (float) $info['topped_up_balance'] : 0,
			'is_available'      => ! empty( $json['is_available'] ),
			'from_cache'        => false,
		);
	}

	/**
	 * Attempts to surface balance / usage info for the Google Gemini API.
	 *
	 * The raw Gemini API key authenticates calls to
	 * `generativelanguage.googleapis.com`, which only exposes model inference
	 * surfaces (generateContent, countTokens, listModels, etc.) — it has NO
	 * billing endpoint. Real usage data lives in the Cloud Billing API
	 * (`cloudbilling.googleapis.com`), which requires OAuth2 / service-account
	 * credentials, not a simple API key.
	 *
	 * So this method does two useful things with just the key we have:
	 *   1. Validates that the key works by calling `v1beta/models` (a cheap,
	 *      no-side-effect listing endpoint). A 200 response confirms the key
	 *      is live; a 4xx confirms it is not.
	 *   2. Returns a WP_Error that points the admin to the Google Cloud
	 *      Console billing page, where they can see real usage / quota.
	 *
	 * If Google ever ships a usage endpoint reachable with an API key, add
	 * its path to `$usage_candidates` and the probe will pick it up
	 * automatically.
	 *
	 * @param string $key Gemini API key.
	 * @return array|WP_Error
	 */
	protected function fetch_gemini_balance( $key ) {
		// Google publishes no balance or usage address for API keys: check that the key works
		// (models list, key sent in a header) and point to the Cloud Console for real usage.
		$response = wp_remote_get(
			'https://generativelanguage.googleapis.com/v1beta/models?pageSize=1',
			array(
				'headers' => array( 'Accept' => 'application/json', 'x-goog-api-key' => $key ),
				'timeout' => 10,
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'gemini_unreachable',
				__( 'Could not reach the Gemini API. Check your network or the API key.', 'neoadaptive-ai-support' )
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 400 === $code || 401 === $code || 403 === $code ) {
			return new WP_Error(
				'gemini_bad_key',
				__( 'Gemini rejected the API key. Generate a new one at https://aistudio.google.com/apikey', 'neoadaptive-ai-support' )
			);
		}

		if ( 200 !== $code ) {
			return new WP_Error(
				'gemini_error',
				sprintf( /* translators: %d: number */ __( 'Gemini responded with HTTP %d.', 'neoadaptive-ai-support' ), $code )
			);
		}

		// Key works — surface the Cloud Console link so the admin can see real usage.
		return new WP_Error(
			'unsupported',
			__( 'Google Gemini does not expose balance or usage via API key. View your real usage in the Google Cloud Console: https://console.cloud.google.com/billing', 'neoadaptive-ai-support' )
		);
	}

	/** Google's own name for "the current fast model": it never goes out of date. */
	const GEMINI_DEFAULT = 'gemini-flash-latest';

	/**
	 * The Gemini models that can hold a conversation, as Google lists them today for this
	 * site's key. Kept for 12 hours; refreshed when the key changes or on request.
	 *
	 * Google retires models and closes older ones to new accounts ("gemini-2.5-flash is no
	 * longer available to new users"): a list written in the plugin made a brand-new key fail
	 * on the default model. Models that speak, draw, transcribe or drive a browser are left
	 * out, as they cannot answer a customer.
	 *
	 * @param bool $force Ask Google again now.
	 * @return array<string,string> Model id => label, "latest" names first, then newest first.
	 */
	public static function gemini_live_models( $force = false ) {
		$known = array(
			'gemini-flash-latest'      => 'Gemini Flash (latest, recommended)',
			'gemini-pro-latest'        => 'Gemini Pro (latest)',
			'gemini-flash-lite-latest' => 'Gemini Flash-Lite (latest, fastest)',
			'gemini-2.5-flash'         => 'Gemini 2.5 Flash (closed to new accounts)',
			'gemini-2.5-pro'           => 'Gemini 2.5 Pro (closed to new accounts)',
		);
		$cached = get_transient( 'ecomai_gemini_models' );
		if ( ! $force && is_array( $cached ) && $cached ) {
			return $cached;
		}
		$key = '';
		if ( function_exists( 'ECOMAI' ) && isset( ECOMAI()->api ) && method_exists( ECOMAI()->api, 'get_api_key' ) ) {
			$key = (string) ECOMAI()->api->get_api_key( 'gemini' );
		}
		delete_transient( 'ecomai_gemini_live' );
		if ( '' === $key ) {
			return $known;
		}
		$response = wp_remote_get( 'https://generativelanguage.googleapis.com/v1beta/models?pageSize=200', array( 'headers' => array( 'x-goog-api-key' => $key ), 'timeout' => 12 ) );
		$data     = is_wp_error( $response ) ? null : json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || empty( $data['models'] ) ) {
			set_transient( 'ecomai_gemini_models', $known, 10 * MINUTE_IN_SECONDS ); // Do not ask again on every page.
			return $known;
		}
		$found = array();
		foreach ( $data['models'] as $model ) {
			$id = preg_replace( '#^models/#', '', (string) ( $model['name'] ?? '' ) );
			if ( 0 !== strpos( $id, 'gemini-' ) || ! in_array( 'generateContent', (array) ( $model['supportedGenerationMethods'] ?? array() ), true ) ) {
				continue;
			}
			if ( preg_match( '/tts|image|banana|embedding|transcribe|robotics|computer-use|omni|audio|live|customtools/i', $id ) ) {
				continue;
			}
			$found[ $id ] = sanitize_text_field( (string) ( $model['displayName'] ?? $id ) );
		}
		if ( ! $found ) {
			return $known;
		}
		uksort(
			$found,
			function ( $a, $b ) {
				$rank = function ( $id ) {
					if ( 'gemini-flash-latest' === $id ) {
						return array( 0, 0 );
					}
					if ( false !== strpos( $id, '-latest' ) ) {
						return array( 1, 0 );
					}
					// Newest version first; a preview after the finished model of the same version.
					$version = preg_match( '/^gemini-(\d+(?:\.\d+)?)/', $id, $m ) ? (float) $m[1] : 0.0;
					return array( false !== strpos( $id, 'preview' ) ? 3 : 2, -$version );
				};
				return $rank( $a ) <=> $rank( $b ) ?: strcmp( $a, $b );
			}
		);
		if ( isset( $found['gemini-flash-latest'] ) ) {
			$found['gemini-flash-latest'] .= ' (recommended: always the current model)';
		}
		set_transient( 'ecomai_gemini_models', $found, 12 * HOUR_IN_SECONDS );
		set_transient( 'ecomai_gemini_live', 1, 12 * HOUR_IN_SECONDS );
		return $found;
	}

	/**
	 * Whether Google's answer means "this model can no longer be used with this key".
	 *
	 * @param mixed $error A WP_Error from a Gemini call.
	 * @return bool
	 */
	protected static function gemini_model_gone( $error ) {
		return self::model_gone( $error );
	}

	/**
	 * Remembers, for the shop owner, that a retired model was replaced on the fly.
	 *
	 * @param string   $model Model that was refused.
	 * @param WP_Error $error Google's message.
	 * @return void
	 */
	protected static function note_gemini_replaced( $model, $error ) {
		delete_transient( 'ecomai_gemini_models' );
		self::note_model_replaced( 'gemini', (string) $model, self::GEMINI_DEFAULT, $error );
	}

	/**
	 * Performs a non-streaming Gemini completion.
	 *
	 * @param array  $config  Provider config.
	 * @param string $system  System prompt.
	 * @param array  $history Message history.
	 * @return string|WP_Error
	 */
	protected function gemini_complete( $config, $system, $history ) {
		$answer = $this->gemini_complete_once( $config, $system, $history );
		// A model Google has retired or closed to this account: answer with the current one
		// instead of failing every customer until someone changes a setting.
		if ( self::gemini_model_gone( $answer ) && self::GEMINI_DEFAULT !== ( $config['model'] ?? '' ) ) {
			$retry             = $config;
			$retry['endpoint'] = str_replace( '/models/' . $config['model'] . ':', '/models/' . self::GEMINI_DEFAULT . ':', (string) $config['endpoint'] );
			$retry['model']    = self::GEMINI_DEFAULT;
			$second            = $this->gemini_complete_once( $retry, $system, $history );
			if ( ! is_wp_error( $second ) ) {
				self::note_gemini_replaced( (string) $config['model'], $answer );
				return $second;
			}
		}
		return $answer;
	}

	protected function gemini_complete_once( $config, $system, $history ) {
		$contents = array();

		// Gemini doesn't have a system role — inject as first user turn.
		$contents[] = array(
			'role'  => 'user',
			'parts' => array( array( 'text' => $system . "\n\nPlease acknowledge this." ) ),
		);
		$contents[] = array(
			'role'  => 'model',
			'parts' => array( array( 'text' => 'Understood. I\'m ready to assist.' ) ),
		);

		foreach ( $history as $msg ) {
			$gemini_role = $msg['role'] === 'assistant' ? 'model' : 'user';
			$contents[]  = array(
				'role'  => $gemini_role,
				'parts' => array( array( 'text' => $msg['content'] ) ),
			);
		}

		$body = array(
			'contents'          => $contents,
			'generationConfig'  => array(
				'temperature'     => $config['temperature'],
				'maxOutputTokens' => $config['max_tokens'],
			),
		);

		$response = wp_remote_post( $config['endpoint'], array(
			'headers' => $config['headers'],
			'body'    => wp_json_encode( $body ),
			'timeout' => $config['timeout'],
		) );

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'http_error', sprintf( 'Gemini HTTP request failed: %s', $response->get_error_message() ) );
		}

		$code     = wp_remote_retrieve_response_code( $response );
		$raw_body = wp_remote_retrieve_body( $response );
		$data     = json_decode( $raw_body, true );

		if ( $code !== 200 ) {
			$msg = $data['error']['message'] ?? sprintf( 'Gemini API returned HTTP %d: %s', $code, substr( $raw_body, 0, 200 ) );
			return new WP_Error( 'api_error', $msg, array( 'status' => $code ) );
		}

		$usage = (array) ( $data['usageMetadata'] ?? array() );
		self::record_usage( 'gemini', (string) $config['model'], (int) ( $usage['promptTokenCount'] ?? 0 ), (int) ( $usage['candidatesTokenCount'] ?? 0 ) + (int) ( $usage['thoughtsTokenCount'] ?? 0 ), (int) ( $usage['cachedContentTokenCount'] ?? 0 ) );
		return $data['candidates'][0]['content']['parts'][0]['text'] ?? '';
	}

	/**
	 * Encrypts a string using AES-256-CBC with WP salts as key material.
	 *
	 * @param string $plaintext Value to encrypt.
	 * @return string Base64-encoded ciphertext (iv::cipher).
	 */
	protected function encrypt( $plaintext ) {
		$key    = $this->derive_key();
		$iv     = openssl_random_pseudo_bytes( 16 );
		$cipher = openssl_encrypt( $plaintext, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv );
		return base64_encode( $iv . '::' . $cipher );
	}

	/**
	 * Decrypts a previously encrypted string.
	 *
	 * @param string $encrypted Base64-encoded ciphertext.
	 * @return string Plain text or empty string on failure.
	 */
	protected function decrypt( $encrypted ) {
		$decoded = base64_decode( $encrypted );
		if ( $decoded === false || strlen( $decoded ) < 18 ) {
			return '';
		}
		// The IV is always exactly 16 bytes; search for '::' starting after it.
		$sep = strpos( $decoded, '::', 16 );
		if ( $sep === false ) {
			return '';
		}
		$iv     = substr( $decoded, 0, 16 );
		$cipher = substr( $decoded, $sep + 2 );
		$key    = $this->derive_key();
		$plain  = openssl_decrypt( $cipher, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv );
		return $plain === false ? '' : $plain;
	}

	/**
	 * Derives a 32-byte encryption key from WordPress salts.
	 *
	 * @return string 32-byte key.
	 */
	protected function derive_key() {
		$salt = defined( 'AUTH_SALT' ) ? AUTH_SALT : wp_salt( 'auth' );
		return substr( hash( 'sha256', $salt . 'wai_api_key', true ), 0, 32 );
	}
}
