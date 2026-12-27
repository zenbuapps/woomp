/**
 * 綠界批次取號：訂單列表頁接著處理剩下的訂單，並更新結果訊息
 */
jQuery(function ($) {
	'use strict';

	var settings = window.woompEcpayBulk;
	var MAX_RETRY = 3;

	function request($notice, task, retry) {
		$.post(settings.url, {
			action: settings.action,
			nonce: settings.nonce,
			job: $notice.data('job'),
			do: task
		}).done(function (response) {
			if (!response || !response.success) {
				fail($notice, retry);
				return;
			}
			if (!response.data.html) {
				$notice.remove();
				return;
			}
			var $next = $(response.data.html);
			$notice.replaceWith($next);
			// busy：另一個分頁正在處理同一批，等一下再看進度
			setTimeout(function () {
				run($next);
			}, response.data.busy ? 3000 : 0);
		}).fail(function () {
			fail($notice, retry);
		});
	}

	// 伺服器端每張訂單都有鎖和紀錄，重試不會重複取號
	function fail($notice, retry) {
		if (retry < MAX_RETRY) {
			setTimeout(function () {
				request($notice, 'run', retry + 1);
			}, 5000);
			return;
		}
		$notice.find('.spinner').remove();
		$notice.append($('<p>').text(settings.error));
	}

	function run($notice) {
		if ($notice.attr('data-state') === 'running') {
			request($notice, 'run', 0);
		}
	}

	$(document).on('click', '.woomp-ecpay-bulk [data-do]', function () {
		var $button = $(this).prop('disabled', true);
		request($button.closest('.woomp-ecpay-bulk'), $button.data('do'), MAX_RETRY);
	});

	$('.woomp-ecpay-bulk').each(function () {
		run($(this));
	});
});
