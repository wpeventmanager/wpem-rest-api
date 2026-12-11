<?php
defined('ABSPATH') || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

/**
 * Variables: $view (list|edit), $key (event key for edit), $flash, $templates, $events, $disabled (event keys switched off).
 */

$wpem_post_url   = admin_url('admin-post.php');
$wpem_title_text = __('App Push Notification Templates', 'wpem-rest-api');
?>

<h3 class="wpem-admin-tab-title">
	<?php echo esc_html($wpem_title_text); ?>
</h3>

<div class="wpem-admin-body wpem-push-tpl">

	<?php if (!empty($flash['message'])) : ?>
		<div class="wpem-push-notice wpem-push-notice-<?php echo esc_attr('error' === $flash['type'] ? 'error' : 'success'); ?>">
			<?php echo esc_html($flash['message']); ?>
		</div>
	<?php endif; ?>

	<?php if ('list' === $view) : ?>

		<p class="wpem-push-intro">
			<?php esc_html_e('Customize the title and message of the push notifications sent to the mobile app. Use the toggle to switch a notification on or off; a notification that is off is not sent to the app. Events without a custom message use the default text shown below. The screen the app opens when a notification is tapped is set automatically for each event.', 'wpem-rest-api'); ?>
		</p>

		<table class="widefat striped wpem-push-table">
			<thead>
				<tr>
					<th class="col-event"><?php esc_html_e('Notification Event', 'wpem-rest-api'); ?></th>
					<th class="col-content"><?php esc_html_e('Title & Message', 'wpem-rest-api'); ?></th>
					<!-- <th class="col-screen"><?php // esc_html_e('Opens Screen', 'wpem-rest-api'); ?></th> -->
					<th class="col-toggle"><?php esc_html_e('Activation', 'wpem-rest-api'); ?></th>
					<th class="col-actions"><?php esc_html_e('Actions', 'wpem-rest-api'); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ($events as $event_key => $event) :
					$tpl     = isset($templates[$event_key]) ? $templates[$event_key] : null;
					$title   = $tpl ? $tpl['title'] : $event['default_title'];
					$message = $tpl ? $tpl['message'] : $event['default_message'];
					$screen  = WPEM_REST_Push_Templates::get_screen($event_key);
					$active  = !in_array($event_key, $disabled, true);
					?>
					<tr class="<?php echo $tpl ? 'is-custom' : 'is-default'; ?><?php echo $active ? '' : ' is-inactive'; ?>">
						<td class="col-event">
							<strong><?php echo esc_html($event['label']); ?></strong>
							<!-- <code class="wpem-push-key"><?php // echo esc_html($event_key); ?></code> -->
							<span class="wpem-push-muted"><?php echo esc_html($event['recipient']); ?></span>
						</td>
						<td class="col-content">
							<div class="wpem-push-row-title"><?php echo esc_html($title); ?></div>
							<div class="wpem-push-row-message"><?php echo wp_kses_post(WPEM_Rest_Push_Templates_Admin::wpem_highlight_tags($message)); ?></div>
						</td>
						<!-- <td class="col-screen">
							<?php // if (WPEM_REST_Push_Templates::SCREEN_NONE === $screen) : ?>
								<span class="wpem-push-pill wpem-push-pill-muted"><?php // esc_html_e('Info only', 'wpem-rest-api'); ?></span>
							<?php // else : ?>
								<span class="wpem-push-pill wpem-push-pill-screen"><?php // echo esc_html($screen); ?></span>
							<?php // endif; ?>
						</td> -->
						<td class="col-toggle">
							<label class="wpem-push-switch" title="<?php esc_attr_e('Send this notification to the app', 'wpem-rest-api'); ?>">
								<input type="checkbox" class="wpem-push-toggle" data-event="<?php echo esc_attr($event_key); ?>" <?php checked($active); ?> />
								<span class="wpem-push-slider"></span>
								<span class="screen-reader-text"><?php echo esc_html(sprintf(/* translators: %s: notification event name. */ __('Activate %s notification', 'wpem-rest-api'), $event['label'])); ?></span>
							</label>
						</td>
						<td class="col-actions">
							<a class="wpem-push-icon-btn wpem-push-icon-edit" href="<?php echo esc_url(WPEM_Rest_Push_Templates_Admin::wpem_list_url(array('view' => 'edit', 'event' => $event_key))); ?>" data-tooltip="<?php esc_attr_e('Edit', 'wpem-rest-api'); ?>" aria-label="<?php esc_attr_e('Edit', 'wpem-rest-api'); ?>"><span class="dashicons dashicons-edit" aria-hidden="true"></span></a>
							<?php if ($tpl) :
								$reset_url = wp_nonce_url(
									add_query_arg(array('action' => 'wpem_rest_reset_push_template', 'notification_event' => $event_key, 'paged' => $paged), $wpem_post_url),
									WPEM_Rest_Push_Templates_Admin::NONCE_ACTION,
									WPEM_Rest_Push_Templates_Admin::NONCE_NAME
								);
								?>
								<button type="submit" class="wpem-push-icon-btn wpem-push-icon-reset wpem-push-confirm" formmethod="post" formaction="<?php echo esc_url($reset_url); ?>" data-confirm="<?php esc_attr_e('Reset this notification to its default title and message?', 'wpem-rest-api'); ?>" data-tooltip="<?php esc_attr_e('Reset to Default', 'wpem-rest-api'); ?>" aria-label="<?php esc_attr_e('Reset to Default', 'wpem-rest-api'); ?>"><span class="dashicons dashicons-image-rotate" aria-hidden="true"></span></button>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<?php if ($total_pages > 1) :
			$wpem_page_links = paginate_links(array(
				'base'      => WPEM_Rest_Push_Templates_Admin::wpem_tab_url() . '&paged=%#%',
				'format'    => '',
				'current'   => $paged,
				'total'     => $total_pages,
				'prev_text' => '&lsaquo;',
				'next_text' => '&rsaquo;',
				'type'      => 'array',
			));
			$wpem_first = ($paged - 1) * $per_page + 1;
			$wpem_last  = min($paged * $per_page, $total_items);
			?>
			<div class="wpem-push-pagination">
				<span class="wpem-push-pagination-info">
					<?php echo esc_html(sprintf(/* translators: 1: first item number, 2: last item number, 3: total items. */ __('Showing %1$d–%2$d of %3$d notifications', 'wpem-rest-api'), $wpem_first, $wpem_last, $total_items)); ?>
				</span>
				<?php if (!empty($wpem_page_links)) : ?>
					<ul class="wpem-push-pagination-links">
						<?php foreach ($wpem_page_links as $wpem_link) : ?>
							<li><?php echo wp_kses_post($wpem_link); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</div>
		<?php endif; ?>

	<?php else :
		$tpl     = isset($templates[$key]) ? $templates[$key] : null;
		$draft   = isset($flash['draft']) && is_array($flash['draft']) ? $flash['draft'] : array();
		$v_title = isset($draft['title']) ? $draft['title'] : ($tpl ? $tpl['title'] : $events[$key]['default_title']);
		$v_msg   = isset($draft['message']) ? $draft['message'] : ($tpl ? $tpl['message'] : $events[$key]['default_message']);
		?>

		<div class="wpem-push-form-wrap">
			<div class="wpem-push-form-main">

				<input type="hidden" name="action" value="wpem_rest_save_push_template" />
				<input type="hidden" name="paged" value="<?php echo esc_attr(WPEM_Rest_Push_Templates_Admin::wpem_current_page()); ?>" />
				<?php wp_nonce_field(WPEM_Rest_Push_Templates_Admin::NONCE_ACTION, WPEM_Rest_Push_Templates_Admin::NONCE_NAME); ?>

				<div class="wpem-push-field">
					<label for="wpem-push-event"><?php esc_html_e('Notification Event', 'wpem-rest-api'); ?></label>
						<input type="hidden" name="notification_event" value="<?php echo esc_attr($key); ?>" />
						<select id="wpem-push-event" disabled="disabled">
							<option><?php echo esc_html($events[$key]['label'] . ' (' . $key . ')'); ?></option>
						</select>
					<p class="description"><?php esc_html_e('The notification event cannot be changed.', 'wpem-rest-api'); ?></p>
				</div>

				<div class="wpem-push-eventinfo" id="wpem-push-eventinfo" hidden>
					<p id="wpem-push-eventinfo-desc"></p>
					<div class="wpem-push-eventinfo-meta">
						<span><strong><?php esc_html_e('Sent to:', 'wpem-rest-api'); ?></strong> <span id="wpem-push-eventinfo-recipient"></span></span>
						<span><strong><?php esc_html_e('Opens screen:', 'wpem-rest-api'); ?></strong> <span id="wpem-push-eventinfo-screen" class="wpem-push-pill"></span></span>
					</div>
				</div>

				<div class="wpem-push-field">
					<label for="wpem-push-title"><?php esc_html_e('Title', 'wpem-rest-api'); ?></label>
					<input type="text" id="wpem-push-title" name="title" class="large-text" maxlength="<?php echo esc_attr(WPEM_REST_Push_Templates::TITLE_MAX); ?>" required="required" value="<?php echo esc_attr($v_title); ?>" />
					<span class="wpem-push-counter" data-for="wpem-push-title"></span>
				</div>

				<div class="wpem-push-field">
					<label for="wpem-push-message"><?php esc_html_e('Notification Message', 'wpem-rest-api'); ?></label>
					<textarea id="wpem-push-message" name="message" class="large-text" rows="4" maxlength="<?php echo esc_attr(WPEM_REST_Push_Templates::MESSAGE_MAX); ?>" required="required"><?php echo esc_textarea($v_msg); ?></textarea>
					<span class="wpem-push-counter" data-for="wpem-push-message"></span>
				</div>

				<div class="wpem-push-field">
					<label><?php esc_html_e('Available Tags', 'wpem-rest-api'); ?></label>
					<div id="wpem-push-tags" class="wpem-push-tags"></div>
					<p class="description"><?php esc_html_e('Click a tag to insert it into the message. It is replaced with the real value when the notification is sent.', 'wpem-rest-api'); ?></p>
				</div>

				<div class="wpem-push-actions">
					<button type="submit" class="wpem-backend-theme-button" formmethod="post" formaction="<?php echo esc_url($wpem_post_url); ?>">
						<?php esc_html_e('Update', 'wpem-rest-api'); ?>
					</button>
					<a class="button" href="<?php echo esc_url(WPEM_Rest_Push_Templates_Admin::wpem_list_url()); ?>"><?php esc_html_e('Cancel', 'wpem-rest-api'); ?></a>
				</div>
			</div>

			<div class="wpem-push-form-side">
				<div class="wpem-push-preview-label"><?php esc_html_e('Live Preview', 'wpem-rest-api'); ?></div>
				<div class="wpem-push-preview">
					<div class="wpem-push-preview-head">
						<span class="wpem-push-preview-logo" id="wpem-push-preview-logo"></span>
						<span class="wpem-push-preview-app" id="wpem-push-preview-app"></span>
						<span class="wpem-push-preview-time" id="wpem-push-preview-time"></span>
					</div>
					<div class="wpem-push-preview-title" id="wpem-push-preview-title"></div>
					<div class="wpem-push-preview-body" id="wpem-push-preview-body"></div>
				</div>
				<p class="description"><?php esc_html_e('The preview uses sample values for the tags.', 'wpem-rest-api'); ?></p>
			</div>
		</div>

	<?php endif; ?>
</div>
