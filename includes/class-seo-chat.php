<?php
/**
 * Autonomous SEO AI Chat (Powered by DeepSeek / Mistral via Seo_Core_AI)
 *
 * Zero external plugin dependencies.
 *
 * @package SeoCoreBest
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Seo_Core_Chat {

	public function __construct() {
		add_action( 'wp_ajax_seo_core_ai_chat', array( $this, 'ajax_chat' ) );
	}

	/**
	 * AJAX: Handle SEO Chat message
	 */
	public function ajax_chat() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'seo_core_chat_nonce', 'nonce', false ) ) {
			wp_send_json_error( 'Нет доступа.' );
		}

		$message     = sanitize_textarea_field( $_POST['message'] ?? '' );
		$history_raw = $_POST['history'] ?? '[]';
		$history     = json_decode( stripslashes( $history_raw ), true );
		if ( ! is_array( $history ) ) {
			$history = array();
		}

		if ( empty( $message ) ) {
			wp_send_json_error( 'Пустое сообщение.' );
		}

		$site_name = get_bloginfo( 'name' );
		$site_url  = home_url();

		$context_blocks = array();
		$msg_lower      = mb_strtolower( $message );

		// Optional: Inject GSC summary if requested
		if ( preg_match( '/gsc|search console|google|клик|показ|запрос/iu', $msg_lower ) && class_exists( 'Seo_Core_GSC' ) ) {
			$gsc   = new Seo_Core_GSC();
			$token = $gsc->get_access_token();
			if ( ! is_wp_error( $token ) ) {
				$gsc_site = $gsc->resolve_site_url( $token );
				$data     = $gsc->get_search_analytics( $token, $gsc_site, 0, '', 30 );
				if ( ! is_wp_error( $data ) && ! empty( $data['rows'] ) ) {
					$top = array();
					foreach ( array_slice( $data['rows'], 0, 15 ) as $row ) {
						$q     = $row['keys'][0] ?? '';
						$c     = $row['clicks'] ?? 0;
						$imp   = $row['impressions'] ?? 0;
						$pos   = round( $row['position'] ?? 0, 1 );
						$top[] = "- {$q}: кликов {$c}, показов {$imp}, позиция {$pos}";
					}
					$context_blocks[] = "Данные Google Search Console (30 дней):\n" . implode( "\n", $top );
				}
			}
		}

		// Optional: Inject Bukvarix keywords if requested
		if ( preg_match( '/ключ|семантик|букварикс|частот|подбер/iu', $msg_lower ) && class_exists( 'Seo_Core_Bukvarix' ) ) {
			$bux = new Seo_Core_Bukvarix();
			$kw  = preg_replace( '/(подбери|ключи|ключевые слова|для|по|запросу|букварикс)/iu', '', $message );
			$kw  = trim( mb_substr( $kw, 0, 60 ) );
			if ( ! empty( $kw ) ) {
				$res = $bux->get_keywords( $kw, 15 );
				if ( ! is_wp_error( $res ) && is_array( $res ) ) {
					$lines = array();
					foreach ( array_slice( $res, 0, 15 ) as $item ) {
						$lines[] = '- ' . ( $item[0] ?? '' ) . ' (частота: ' . ( $item[3] ?? 0 ) . ')';
					}
					$context_blocks[] = "Ключевые слова Букварикс по теме «{$kw}»:\n" . implode( "\n", $lines );
				}
			}
		}

		$system_prompt = "Ты — профессиональный SEO-ассистент сайта «{$site_name}» ({$site_url}). Отвечай на русском языке, структурированно в формате Markdown. Опирайся на реальные данные (если они переданы в контексте) и не выдумывай несуществующие метрики.";

		if ( ! empty( $context_blocks ) ) {
			$system_prompt .= "\n\nКОНТЕКСТ ДАННЫХ САЙТА:\n" . implode( "\n\n", $context_blocks );
		}

		$messages = array(
			array(
				'role'    => 'system',
				'content' => $system_prompt,
			),
		);

		foreach ( array_slice( $history, -6 ) as $h ) {
			if ( isset( $h['role'], $h['content'] ) && in_array( $h['role'], array( 'user', 'assistant' ), true ) ) {
				$messages[] = array(
					'role'    => $h['role'],
					'content' => sanitize_textarea_field( $h['content'] ),
				);
			}
		}

		$messages[] = array(
			'role'    => 'user',
			'content' => $message,
		);

		$result = Seo_Core_AI::chat_completion( $messages, array(
			'temperature' => 0.5,
			'max_tokens'  => 2000,
		) );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}

		wp_send_json_success( array(
			'reply'    => $result['content'],
			'provider' => $result['provider'],
			'model'    => $result['model'],
		) );
	}

	/**
	 * Render SEO AI Chat UI
	 */
	public static function render_page() {
		$nonce    = wp_create_nonce( 'seo_core_chat_nonce' );
		$provider = Seo_Core_Options::get( 'ai_provider', 'deepseek' );
		?>
		<div class="seo-chat-container" style="max-width:900px;background:#fff;border:1px solid #e2e8f0;border-radius:10px;overflow:hidden;box-shadow:0 2px 8px rgba(0,0,0,0.04);">
			<div style="background:linear-gradient(135deg,#1e293b 0%,#0f172a 100%);color:#fff;padding:14px 20px;display:flex;justify-content:space-between;align-items:center;">
				<div>
					<strong style="font-size:16px;">🤖 SEO AI Ассистент</strong>
					<span style="font-size:12px;color:#94a3b8;margin-left:10px;">Провайдер: <?php echo esc_html( ucfirst( $provider ) ); ?></span>
				</div>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=seo-core-best-ai&tab=settings' ) ); ?>" class="button button-small">⚙️ Настройки API</a>
			</div>

			<div id="seo-chat-messages" style="height:440px;overflow-y:auto;padding:20px;background:#f8fafc;display:flex;flex-direction:column;gap:12px;">
				<div style="align-self:flex-start;max-width:80%;background:#fff;border:1px solid #e2e8f0;padding:12px 16px;border-radius:10px;font-size:14px;line-height:1.5;">
					Привет! Я встроенный SEO-ассистент сайта <strong><?php echo esc_html( get_bloginfo( 'name' ) ); ?></strong>. Задайте вопрос по SEO, текстам, мета-тегам, аналитике GSC/Яндекс или подбору ключей.
				</div>
			</div>

			<div style="padding:14px 20px;border-top:1px solid #e2e8f0;background:#fff;display:flex;gap:10px;">
				<textarea id="seo-chat-input" rows="2" placeholder="Например: Проанализируй запросы из GSC или предложи структуру статьи..." style="flex:1;resize:none;padding:10px;border:1px solid #cbd5e1;border-radius:6px;"></textarea>
				<button type="button" id="seo-chat-send" class="button button-primary" style="height:auto;padding:0 22px;font-weight:600;">Отправить</button>
			</div>
		</div>

		<script>
		jQuery(function($){
			var chatHistory = [];
			var nonce = '<?php echo esc_js( $nonce ); ?>';

			function appendMsg(role, text) {
				var isUser = role === 'user';
				var bg = isUser ? '#2563eb' : '#ffffff';
				var fg = isUser ? '#ffffff' : '#1e293b';
				var align = isUser ? 'flex-end' : 'flex-start';
				var border = isUser ? 'none' : '1px solid #e2e8f0';
				var safe = $('<div>').text(text).html().replace(/\n/g, '<br>');
				var $el = $('<div>').css({
					'align-self': align,
					'max-width': '82%',
					'background': bg,
					'color': fg,
					'border': border,
					'padding': '10px 14px',
					'border-radius': '10px',
					'font-size': '14px',
					'line-height': '1.5'
				}).html(safe);
				$('#seo-chat-messages').append($el);
				$('#seo-chat-messages').scrollTop($('#seo-chat-messages')[0].scrollHeight);
			}

			function sendMsg() {
				var msg = $.trim($('#seo-chat-input').val());
				if (!msg) return;
				$('#seo-chat-input').val('');
				appendMsg('user', msg);
				$('#seo-chat-send').prop('disabled', true).text('Думаю...');

				$.post(ajaxurl, {
					action: 'seo_core_ai_chat',
					nonce: nonce,
					message: msg,
					history: JSON.stringify(chatHistory)
				}, function(res){
					$('#seo-chat-send').prop('disabled', false).text('Отправить');
					if (res.success) {
						appendMsg('assistant', res.data.reply);
						chatHistory.push({ role: 'user', content: msg });
						chatHistory.push({ role: 'assistant', content: res.data.reply });
					} else {
						appendMsg('assistant', '⚠️ Ошибка: ' + (res.data || 'Не удалось получить ответ'));
					}
				}).fail(function(){
					$('#seo-chat-send').prop('disabled', false).text('Отправить');
					appendMsg('assistant', '⚠️ Ошибка сети при обращении к серверу.');
				});
			}

			$('#seo-chat-send').on('click', sendMsg);
			$('#seo-chat-input').on('keydown', function(e){
				if (e.key === 'Enter' && !e.shiftKey) {
					e.preventDefault();
					sendMsg();
				}
			});
		});
		</script>
		<?php
	}
}
