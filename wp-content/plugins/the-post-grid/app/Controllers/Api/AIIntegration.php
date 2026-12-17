<?php

namespace RT\ThePostGrid\Controllers\Api;

// Do not allow directly accessing this file.
if ( ! defined( 'ABSPATH' ) ) {
	exit( 'This script cannot be accessed directly.' );
}

class AIIntegration {
	public function __construct() {
		add_action( 'rest_api_init', [ $this, 'register_post_route' ] );
	}

	public function register_post_route() {
		register_rest_route(
			'rttpg/v1',
			'ai',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'chatgpt_callback' ],
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
			]
		);
	}

	/**
	 * Handles AI response based on the selected AI type (chatgpt, gemini or claude).
	 *
	 * @param array $data Request data containing AI type and content parameters.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function chatgpt_callback( $data ) {
		$aiType = ! empty( $data['aiType'] ) ? sanitize_text_field( $data['aiType'] ) : '';

		if ( empty( $aiType ) ) {
			return new \WP_Error( 'rttpg_error', esc_html__( 'AI Type is empty', 'the-post-grid' ), [ 'status' => 400 ] );
		}

		if ( 'chatgpt' === $aiType ) {
			return $this->ai_response( $data, 'chatgpt' );
		}

		if ( 'gemini' === $aiType ) {
			return $this->ai_response( $data, 'gemini' );
		}

		if ( 'claude' === $aiType ) {
			return $this->ai_response( $data, 'claude' );
		}

		return new \WP_Error( 'rttpg_error', esc_html__( 'Unsupported AI type', 'the-post-grid' ), [ 'status' => 400 ] );
	}

	/**
	 * Prepares and sends AI request (ChatGPT, Gemini or Claude) based on type.
	 *
	 * @param array  $data    User input and content data.
	 * @param string $aiType  'chatgpt', 'gemini' or 'claude'.
	 *
	 * @return \WP_REST_Response
	 */
	public function ai_response( $data, $aiType ) {
		$settings = get_option( rtTPG()->options['settings'] );

		// The admin's API key may only be used while that AI provider is switched on.
		if ( empty( $settings[ $aiType . '_status' ] ) || empty( $settings[ $aiType . '_secret_key' ] ) ) {
			return new \WP_Error( 'rttpg_ai_disabled', esc_html__( 'This AI provider is not enabled.', 'the-post-grid' ), [ 'status' => 403 ] );
		}

		// Limit each user to a reasonable number of paid AI requests.
		$rate_key   = 'rttpg_ai_rate_' . get_current_user_id();
		$rate_count = (int) get_transient( $rate_key );
		if ( $rate_count >= 20 ) {
			return new \WP_Error( 'rttpg_ai_rate_limited', esc_html__( 'Too many AI requests. Please try again in a few minutes.', 'the-post-grid' ), [ 'status' => 429 ] );
		}
		set_transient( $rate_key, $rate_count + 1, 10 * MINUTE_IN_SECONDS );

		$isChatGPT = ( 'chatgpt' === $aiType );
		$isClaude  = ( 'claude' === $aiType );

		$default_models = [
			'chatgpt' => 'gpt-3.5-turbo',
			'gemini'  => 'gemini-pro',
			'claude'  => 'claude-sonnet-5-5',
		];

		$api_key       = $settings[ $aiType . '_secret_key' ] ?? '';
		$model         = ! empty( $settings[ $aiType . '_model' ] ) ? $settings[ $aiType . '_model' ] : $default_models[ $aiType ];
		$response_time = intval( $settings[ $aiType . '_response_time' ] ?? 50 );
		$content_limit = intval( $settings[ $aiType . '_max_tokens' ] ?? 1200 );

		$writingStyle  = sanitize_text_field( $data['writingStyle'] ?? '' );
		$language      = sanitize_text_field( $data['language'] ?? '' );
		$headingNumber = sanitize_text_field( $data['headingNumber'] ?? '' );
		$headingTag    = sanitize_text_field( $data['headingTag'] ?? '' );
		$request_txt   = mb_substr( sanitize_text_field( $data['request_txt'] ?? '' ), 0, 2000 );

		$send_data = [
			'status'  => 'ok',
			'content' => '',
		];

		if ( ! $api_key ) {
			$send_data['status']  = 'error';
			$send_data['content'] = sprintf(
				'<h3>%s</h3>',
				sprintf(
					/* translators: 1: AI service name, 2: settings screen name. */
					esc_html__( 'Please enter the %1$s API key in [ The Post Grid > Settings > %2$s ]', 'the-post-grid' ),
					esc_html( $aiType ),
					esc_html( ucfirst( $aiType ) )
				)
			);
			return rest_ensure_response( $send_data );
		}

		$instruction_text = $this->build_instruction_text( $request_txt, $writingStyle, $headingNumber, $headingTag, $language );

		if ( $isChatGPT ) {
			$url  = 'https://api.openai.com/v1/chat/completions';
			$body = wp_json_encode( [
				'model'       => $model,
				'messages'    => [ [ 'role' => 'user', 'content' => $instruction_text ] ],
				'temperature' => 0.7,
				'max_tokens'  => $content_limit,
			] );
			$headers = [ 'Content-Type' => 'application/json', 'Authorization' => "Bearer $api_key" ];
		} elseif ( $isClaude ) {
			$url  = 'https://api.anthropic.com/v1/messages';
			$body = wp_json_encode( [
				'model'      => $model,
				'max_tokens' => max( 1, $content_limit ),
				'messages'   => [ [ 'role' => 'user', 'content' => $instruction_text ] ],
			] );
			$headers = [
				'Content-Type'      => 'application/json',
				'x-api-key'         => $api_key,
				'anthropic-version' => '2023-06-01',
			];
		} else {
			$url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$api_key}";
			$body = wp_json_encode( [
				'contents' => [ [ 'parts' => [ [ 'text' => $instruction_text ] ] ] ],
			] );
			$headers = [ 'Content-Type' => 'application/json' ];
		}

		$response = wp_safe_remote_post( $url, [
			'headers' => $headers,
			'body'    => $body,
			'timeout' => $response_time,
		] );

		if ( is_wp_error( $response ) ) {
			$send_data['status']  = 'error';
			$send_data['content'] = '<h3>' . esc_html__( 'Something is wrong...', 'the-post-grid' ) . '</h3>';
			return rest_ensure_response( $send_data );
		}

		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( isset( $data['error'] ) ) {
			$send_data['status']  = 'error';
			$send_data['content'] = esc_html( $data['error']['message'] ?? __( 'Something is wrong...', 'the-post-grid' ) );
		} else {
			if ( $isChatGPT ) {
				$content   = $data['choices'][0]['message']['content'] ?? '';
				$truncated = 'length' === ( $data['choices'][0]['finish_reason'] ?? '' );
			} elseif ( $isClaude ) {
				$content   = $this->claude_text( $data );
				$truncated = 'max_tokens' === ( $data['stop_reason'] ?? '' );
			} else {
				$content   = $data['candidates'][0]['content']['parts'][0]['text'] ?? '';
				$truncated = 'MAX_TOKENS' === ( $data['candidates'][0]['finishReason'] ?? '' );
			}

			$content = $this->clean_ai_html( $content, $truncated );

			$send_data['content'] = wp_kses_post( ( 'html' !== $writingStyle ) ? nl2br( $content ) : $content );

			if ( $truncated ) {
				$send_data['notice'] = esc_html__( 'The response was cut short by the Max Tokens limit. Increase Max Tokens in AI settings for full content.', 'the-post-grid' );
			}
		}

		return rest_ensure_response( $send_data );
	}

	/**
	 * Cleans AI generated HTML so the block editor can convert it to blocks.
	 *
	 * Removes markdown code fences and document/layout wrappers (<article>, <body>…)
	 * which the editor cannot map to blocks, and drops a half-written tag left
	 * when the response hit the token limit.
	 *
	 * @param string $content   Raw AI output.
	 * @param bool   $truncated Whether the provider stopped at the token limit.
	 *
	 * @return string
	 */
	private function clean_ai_html( $content, $truncated = false ) {
		$content = trim( (string) $content );

		// Markdown code fences: ```html ... ```.
		$content = preg_replace( '/^```[a-zA-Z]*\s*|\s*```$/m', '', $content );

		// Document parts and layout wrappers – keep their inner content.
		$content = preg_replace( '/<!DOCTYPE[^>]*>|<head\b[^>]*>.*?<\/head>/is', '', $content );
		$content = preg_replace( '/<\/?(?:html|body|article|section|main|header|footer|div)\b[^>]*>/i', '', $content );

		// A tag cut in half by the token limit, e.g. "...music</".
		if ( $truncated ) {
			$content = preg_replace( '/<[^>]*$/', '', $content );
		}

		return trim( $content );
	}

	/**
	 * Joins the text blocks of a Claude Messages API response.
	 *
	 * @param array $data Decoded API response.
	 *
	 * @return string
	 */
	private function claude_text( $data ) {
		$text = '';

		if ( empty( $data['content'] ) || ! is_array( $data['content'] ) ) {
			return $text;
		}

		foreach ( $data['content'] as $block ) {
			if ( isset( $block['type'], $block['text'] ) && 'text' === $block['type'] ) {
				$text .= $block['text'];
			}
		}

		return $text;
	}

	/**
	 * Builds the full instruction text by adding style, language, and heading directions.
	 *
	 * @param string $text          Base user request.
	 * @param string $writingStyle  Writing style (e.g. html).
	 * @param string $headingNumber Number of headings.
	 * @param string $headingTag    Heading tag (e.g. h2, h3).
	 * @param string $language      Language of the output.
	 *
	 * @return string
	 */
	private function build_instruction_text( $text, $writingStyle, $headingNumber, $headingTag, $language ) {
		$direction = [];

		if ( 'html' === $writingStyle ) {
			/* translators: %s: topic the content should be written about. */
			$text        = sprintf( esc_html__( 'Write a post content on this topic- %s', 'the-post-grid' ), $text );
			$direction[] = esc_html__( 'write everything in html tag, do not add any style attribute', 'the-post-grid' );
			$direction[] = esc_html__( 'return only the post body content without html, head, body, article, section, main or div wrapper tags and without markdown code fences', 'the-post-grid' );

			if ( $headingNumber ) {
				/* translators: 1: number of headings, 2: heading tag such as h2. */
				$direction[] = sprintf( esc_html__( 'and use %1$s %2$s html headings for the content', 'the-post-grid' ), $headingNumber, $headingTag );
			}
		}

		if ( $language ) {
			/* translators: %s: output language. */
			$direction[] = sprintf( esc_html__( 'write everything in %s language', 'the-post-grid' ), $language );
		}

		if ( ! empty( $direction ) ) {
			$text .= ' ( ' . implode( ' ', $direction ) . ' )';
		}

		return $text;
	}


}
