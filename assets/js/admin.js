(function ($) {
	'use strict';

	$(function () {
		// Select-all checkbox.
		$('#dlc-select-all').on('change', function () {
			$('.dlc-row-checkbox').prop('checked', $(this).is(':checked'));
		});

		// Batched "Scan Now" runner.
		function startScanNow() {
			var $btns = $('.dlc-scan-now-trigger');
			if ($btns.prop('disabled')) {
				return;
			}

			var $icons = $btns.find('.dashicons');
			var $wrap = $('#dlc-scan-progress-wrap');
			var $bar = $('#dlc-scan-progress-bar');
			var $text = $('#dlc-scan-progress-text');

			$btns.prop('disabled', true);
			$icons.addClass('dlc-spin');
			$wrap.show();
			$bar.css('width', '5%');
			$text.text(dlcAdmin.i18n.scanning);

			function runBatch(offset, linksChecked, brokenFound) {
				$.post(dlcAdmin.ajaxUrl, {
					action: 'dlc_run_scan_batch',
					nonce: dlcAdmin.nonce,
					offset: offset,
					links_checked: linksChecked,
					broken_found: brokenFound
				})
					.done(function (response) {
						if (!response || !response.success) {
							$text.text(dlcAdmin.i18n.scanError);
							$btns.prop('disabled', false);
							$icons.removeClass('dlc-spin');
							return;
						}

						var data = response.data;
						var total = parseInt(data.total_posts, 10) || 0;
						var processed = parseInt(data.processed, 10) || 0;
						var pct = total > 0 ? Math.min(100, Math.round((processed / total) * 100)) : 100;

						$bar.css('width', pct + '%');
						$text.text(
							'Scanned ' + processed + ' of ' + total + ' items (' +
							data.links_checked + ' links checked)...'
						);

						if (data.completed) {
							$bar.css('width', '100%');
							$text.text(dlcAdmin.i18n.scanComplete);
							window.setTimeout(function () {
								window.location.href = dlcAdmin.linksTabUrl;
							}, 600);
						} else {
							runBatch(data.next_offset, data.links_checked, data.broken_found);
						}
					})
					.fail(function () {
						$text.text(dlcAdmin.i18n.scanError);
						$btns.prop('disabled', false);
						$icons.removeClass('dlc-spin');
					});
			}

			runBatch(0, 0, 0);
		}

		$(document).on('click', '.dlc-scan-now-trigger', startScanNow);

		// Auto-start scan when arriving via Plugins page "Scan Now" action link.
		if (window.location.search.indexOf('dlc_autostart=1') !== -1) {
			startScanNow();
		}

		// Toggle inline URL editor.
		$(document).on('click', '.dlc-open-editor-btn', function () {
			var linkId = $(this).data('link-id');
			var $editor = $('#dlc-editor-' + linkId);
			$editor.slideToggle(150, function () {
				if ($editor.is(':visible')) {
					$editor.find('.dlc-new-url-input').trigger('focus').trigger('select');
				}
			});
		});

		// Cancel inline URL editor.
		$(document).on('click', '.dlc-cancel-edit-btn', function () {
			var linkId = $(this).data('link-id');
			var $editor = $('#dlc-editor-' + linkId);
			$editor.find('.dlc-inline-feedback').removeClass('is-error is-success').text('');
			$editor.slideUp(150);
		});

		// Save replacement URL via AJAX.
		$(document).on('click', '.dlc-save-url-btn', function () {
			var $btn = $(this);
			var linkId = $btn.data('link-id');
			var $row = $('#dlc-row-' + linkId);
			var $editor = $('#dlc-editor-' + linkId);
			var $feedback = $editor.find('.dlc-inline-feedback');
			var newUrl = $.trim($('#dlc-new-url-' + linkId).val());
			var replaceAll = $editor.find('.dlc-replace-all-cb').is(':checked') ? 1 : 0;
			var verifyUrl = $editor.find('.dlc-verify-url-cb').is(':checked') ? 1 : 0;

			// Optional Pro fields (Target dropdown + Rel checkboxes). They only
			// exist when Dead Link Checker Pro is active; without it these stay
			// empty and the replacement is unchanged.
			var linkTarget = '';
			var linkRel = [];
			var $targetSelect = $editor.find('.dlc-link-target');
			if ($targetSelect.length) {
				linkTarget = $targetSelect.val() || '';
			}
			$editor.find('.dlc-link-rel:checked').each(function () {
				linkRel.push($(this).val());
			});

			// Optional Pro field (301 redirect checkbox). It only exists
			// when Dead Link Checker Pro is active and the old URL is on
			// this site; without it the value stays 0 and nothing changes.
			var createRedirect = $editor.find('.dlc-create-redirect-cb').is(':checked') ? 1 : 0;

			if (!newUrl) {
				$feedback.removeClass('is-success').addClass('is-error').text(dlcAdmin.i18n.emptyUrl);
				return;
			}

			var originalLabel = $btn.text();
			$btn.prop('disabled', true).text(dlcAdmin.i18n.saving);
			$feedback.removeClass('is-error is-success').text('');

			$.post(dlcAdmin.ajaxUrl, {
				action: 'dlc_replace_url',
				nonce: dlcAdmin.nonce,
				link_id: linkId,
				new_url: newUrl,
				replace_all: replaceAll,
				verify_url: verifyUrl,
				link_target: linkTarget,
				link_rel: linkRel,
				create_redirect: createRedirect
			})
				.done(function (response) {
					if (!response || !response.success) {
						var errMsg = (response && response.data && response.data.message)
							? response.data.message
							: 'Failed to update URL.';
						$feedback.removeClass('is-success').addClass('is-error').text(errMsg);
						$btn.prop('disabled', false).text(originalLabel);
						return;
					}

					var data = response.data;

					if (data.posts_updated === 0 && data.warnings && data.warnings.length) {
						$feedback.removeClass('is-success').addClass('is-error').text(data.warnings.join(' '));
						$btn.prop('disabled', false).text(originalLabel);
						return;
					}

					var successText = dlcAdmin.i18n.replacedSuccess;
					if (data.warnings && data.warnings.length) {
						// Add-ons (e.g. Pro) append notes here, such as whether
						// a 301 redirect was created or why one was refused.
						successText += ' ' + data.warnings.join(' ');
					}
					$feedback.removeClass('is-error').addClass('is-success').text(successText);

					if (replaceAll && data.posts_updated > 1) {
						window.setTimeout(function () {
							window.location.reload();
						}, 600);
						return;
					}

					$row.find('.dlc-badge')
						.removeClass('dlc-badge-error dlc-badge-ignored')
						.addClass('dlc-badge-fixed')
						.text(dlcAdmin.i18n.fixedBadge);
					$row.find('.dlc-error-detail').remove();
					$row.find('.dlc-open-editor-btn').remove();

					$row.find('.dlc-replaced-note').remove();
					var $note = $('<div class="dlc-replaced-note"></div>').text('Replaced with: ');
					$note.append(
						$('<a></a>')
							.attr('href', data.new_url)
							.attr('target', '_blank')
							.attr('rel', 'noopener noreferrer')
							.text(data.new_url)
					);
					$row.find('.dlc-url-cell').append($note);

					window.setTimeout(function () {
						$editor.slideUp(150);
					}, 500);
				})
				.fail(function () {
					$feedback.removeClass('is-success').addClass('is-error').text('Request failed.');
					$btn.prop('disabled', false).text(originalLabel);
				});
		});

		// Recheck a single link via AJAX.
		$(document).on('click', '.dlc-recheck-btn', function () {
			var $btn = $(this);
			var linkId = $btn.data('link-id');
			var $row = $('#dlc-row-' + linkId);
			var originalText = $btn.text();

			$btn.prop('disabled', true).text(dlcAdmin.i18n.rechecking);

			$.post(dlcAdmin.ajaxUrl, {
				action: 'dlc_recheck_link',
				nonce: dlcAdmin.nonce,
				link_id: linkId
			})
				.done(function (response) {
					if (!response || !response.success) {
						$btn.prop('disabled', false).text(originalText);
						return;
					}

					var data = response.data;
					if (!data.is_broken) {
						$row.find('.dlc-badge')
							.removeClass('dlc-badge-error')
							.addClass('dlc-badge-fixed')
							.text(dlcAdmin.i18n.fixedBadge);
						$row.find('.dlc-error-detail').text(dlcAdmin.i18n.linkWorking);
						$row.fadeOut(700, function () {
							$(this).remove();
						});
					} else {
						var badgeText = data.http_code ? 'HTTP ' + data.http_code : 'Unreachable';
						var isUncertain = data.state === 'uncertain';
						$row.find('.dlc-badge')
							.removeClass('dlc-badge-error dlc-badge-uncertain')
							.addClass(isUncertain ? 'dlc-badge-uncertain' : 'dlc-badge-error')
							.text(badgeText);
						$row.find('.dlc-error-detail').text(data.error_message || '');
						$btn.prop('disabled', false).text(originalText);
					}
				})
				.fail(function () {
					$btn.prop('disabled', false).text(originalText);
				});
		});
	});
})(jQuery);
