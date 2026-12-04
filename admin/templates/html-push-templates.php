<?php
defined('ABSPATH') || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

/**
 * Variables: $view (list|add|edit), $key (event key for add/edit), $flash, $templates, $events.
 */

$wpem_post_url   = admin_url('admin-post.php');
$wpem_add_url    = WPEM_Rest_Push_Templates_Admin::wpem_tab_url(array('view' => 'add'));
$wpem_all_done   = count($templates) >= count($events);
$wpem_title_text = __('App Push Notification Templates', 'wpem-rest-api');
?>

<h3 class="wpem-admin-tab-title">
	<?php echo esc_html($wpem_title_text); ?>
	<?php if ('list' === $view && !$wpem_all_done) : ?>
		<a class="wpem-backend-theme-button" href="<?php echo esc_url($wpem_add_url); ?>">+ <?php esc_html_e('Add Template', 'wpem-rest-api'); ?></a>
	<?php endif; ?>
</h3>

<div class="wpem-admin-body wpem-push-tpl">

	<?php if (!empty($flash['message'])) : ?>
		<div class="wpem-push-notice wpem-push-notice-<?php echo esc_attr('error' === $flash['type'] ? 'error' : 'success'); ?>">
			<?php echo esc_html($flash['message']); ?>
		</div>
	<?php endif; ?>

	<?php if ('list' === $view) : ?>

		<p class="wpem-push-intro">
			<?php esc_html_e('Customize the title and message of the push notifications sent to the mobile app. Events without a custom template use the default text shown below. The screen the app opens when a notification is tapped is set automatically for each event.', 'wpem-rest-api'); ?>
		</p>

		<table class="widefat striped wpem-push-table">
			<thead>
				<tr>
					<th class="col-event"><?php esc_html_e('Notification Event', 'wpem-rest-api'); ?></th>
					<th class="col-content"><?php esc_html_e('Title & Message', 'wpem-rest-api'); ?></th>
					<th class="col-screen"><?php esc_html_e('Opens Screen', 'wpem-rest-api'); ?></th>
					<th class="col-status"><?php esc_html_e('Template', 'wpem-rest-api'); ?></th>
					<th class="col-actions"><?php esc_html_e('Actions', 'wpem-rest-api'); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ($events as $event_key => $event) :
					$tpl     = isset($templates[$event_key]) ? $templates[$event_key] : null;
					$title   = $tpl ? $tpl['title'] : $event['default_title'];
					$message = $tpl ? $tpl['message'] : $event['default_message'];
					$screen  = WPEM_REST_Push_Templates::get_screen($event_key);
					?>
					<tr class="<?php echo $tpl ? 'is-custom' : 'is-default'; ?>">
						<td class="col-event">
							<strong><?php echo esc_html($event['label']); ?></strong>
							<code class="wpem-push-key"><?php echo esc_html($event_key); ?></code>
							<span class="wpem-push-muted"><?php echo esc_html($event['recipient']); ?></span>
						</td>
						<td class="col-content">
							<div class="wpem-push-row-title"><?php echo esc_html($title); ?></div>
							<div class="wpem-push-row-message"><?php echo wp_kses_post(WPEM_Rest_Push_Templates_Admin::wpem_highlight_tags($message)); ?></div>
						</td>
						<td class="col-screen">
							<?php if (WPEM_REST_Push_Templates::SCREEN_NONE === $screen) : ?>
								<span class="wpem-push-pill wpem-push-pill-muted"><?php esc_html_e('Info only', 'wpem-rest-api'); ?></span>
							<?php else : ?>
								<span class="wpem-push-pill wpem-push-pill-screen"><?php echo esc_html($screen); ?></span>
							<?php endif; ?>
						</td>
						<td class="col-status">
							<?php if ($tpl) : ?>
								<span class="wpem-push-pill wpem-push-pill-custom"><?php esc_html_e('Custom', 'wpem-rest-api'); ?></span>
								<span class="wpem-push-muted">
									<?php
									/* translators: %s: date the template was last changed. */
									printf(esc_html__('Updated %s', 'wpem-rest-api'), esc_html(wp_date(get_option('date_format'), (int) $tpl['updated'])));
									?>
								</span>
							<?php else : ?>
								<span class="wpem-push-pill wpem-push-pill-default"><?php esc_html_e('Default', 'wpem-rest-api'); ?></span>
							<?php endif; ?>
						</td>
						<td class="col-actions">
							<?php if ($tpl) :
								$delete_url = wp_nonce_url(
									add_query_arg(array('action' => 'wpem_rest_delete_push_template', 'notification_event' => $event_key), $wpem_post_url),
									WPEM_Rest_Push_Templates_Admin::NONCE_ACTION,
									WPEM_Rest_Push_Templates_Admin::NONCE_NAME
								);
								?>
								<a class="button button-small" href="<?php echo esc_url(WPEM_Rest_Push_Templates_Admin::wpem_tab_url(array('view' => 'edit', 'event' => $event_key))); ?>"><?php esc_html_e('Edit', 'wpem-rest-api'); ?></a>
								<button type="submit" class="button button-small wpem-push-delete" formmethod="post" formaction="<?php echo esc_url($delete_url); ?>" data-confirm="<?php esc_attr_e('Delete this template? The event will go back to its default message.', 'wpem-rest-api'); ?>"><?php esc_html_e('Delete', 'wpem-rest-api'); ?></button>
							<?php else : ?>
								<a class="button button-small button-primary" href="<?php echo esc_url(WPEM_Rest_Push_Templates_Admin::wpem_tab_url(array('view' => 'add', 'event' => $event_key))); ?>"><?php esc_html_e('Create', 'wpem-rest-api'); ?></a>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

	<?php else :
		$is_edit  = ('edit' === $view);
		$tpl      = $is_edit ? $templates[$key] : null;
		$draft    = isset($flash['draft']) && is_array($flash['draft']) ? $flash['draft'] : array();
		$v_title  = isset($draft['title']) ? $draft['title'] : ($tpl ? $tpl['title'] : '');
		$v_msg    = isset($draft['message']) ? $draft['message'] : ($tpl ? $tpl['message'] : '');
		$selected = isset($events[$key]) ? $key : '';
		?>

		<div class="wpem-push-form-wrap">
			<div class="wpem-push-form-main">

				<input type="hidden" name="action" value="wpem_rest_save_push_template" />
				<input type="hidden" name="mode" value="<?php echo esc_attr($is_edit ? 'edit' : 'add'); ?>" />
				<?php wp_nonce_field(WPEM_Rest_Push_Templates_Admin::NONCE_ACTION, WPEM_Rest_Push_Templates_Admin::NONCE_NAME); ?>

				<div class="wpem-push-field">
					<label for="wpem-push-event"><?php esc_html_e('Notification Event', 'wpem-rest-api'); ?></label>
					<?php if ($is_edit) : ?>
						<input type="hidden" name="notification_event" value="<?php echo esc_attr($key); ?>" />
						<select id="wpem-push-event" disabled="disabled">
							<option><?php echo esc_html($events[$key]['label'] . ' (' . $key . ')'); ?></option>
						</select>
						<p class="description"><?php esc_html_e('The notification event cannot be changed after the template is created.', 'wpem-rest-api'); ?></p>
					<?php else : ?>
						<select id="wpem-push-event" name="notification_event" required="required">
							<option value=""><?php esc_html_e('Select notification event…', 'wpem-rest-api'); ?></option>
							<?php foreach ($events as $event_key => $event) :
								if (isset($templates[$event_key])) {
									continue; // One template per event.
								} ?>
								<option value="<?php echo esc_attr($event_key); ?>" <?php selected($selected, $event_key); ?>><?php echo esc_html($event['label'] . ' (' . $event_key . ')'); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e('Only events that do not have a template yet are listed.', 'wpem-rest-api'); ?></p>
					<?php endif; ?>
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
						<?php echo esc_html($is_edit ? __('Update Template', 'wpem-rest-api') : __('Create Template', 'wpem-rest-api')); ?>
					</button>
					<a class="button" href="<?php echo esc_url(WPEM_Rest_Push_Templates_Admin::wpem_tab_url()); ?>"><?php esc_html_e('Cancel', 'wpem-rest-api'); ?></a>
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
