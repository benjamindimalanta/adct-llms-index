(function ($) {
	'use strict';

	function addSoldRule() {
		var template = $('#adct-llms-rule-template').html();
		if (!template) {
			return;
		}

		var index = $('#adct-llms-sold-rules .adct-llms-rule-row').length;
		$('#adct-llms-sold-rules').append(template.replace(/__INDEX__/g, String(index)));
	}

	function regenerate() {
		var $button = $('#adct-llms-regenerate');
		$button.prop('disabled', true).text(adctLlmsAdmin.i18n.generating);

		$.post(adctLlmsAdmin.ajaxUrl, {
			action: 'adct_llms_regenerate',
			nonce: adctLlmsAdmin.nonce
		})
			.done(function (response) {
				if (!response || !response.success) {
					window.alert((response && response.data && response.data.message) || adctLlmsAdmin.i18n.error);
					return;
				}

				$('#adct-llms-preview-llms').val(response.data.llms || '');
				$('#adct-llms-preview-full').val(response.data.full || '');
				window.alert(response.data.message || adctLlmsAdmin.i18n.done);
			})
			.fail(function () {
				window.alert(adctLlmsAdmin.i18n.error);
			})
			.always(function () {
				$button.prop('disabled', false).text('Regenerate now');
			});
	}

	function preview(file) {
		$.post(adctLlmsAdmin.ajaxUrl, {
			action: 'adct_llms_preview',
			nonce: adctLlmsAdmin.nonce,
			file: file
		}).done(function (response) {
			if (!response || !response.success) {
				return;
			}

			if (file === 'full') {
				$('#adct-llms-preview-full').val(response.data.content || '');
			} else {
				$('#adct-llms-preview-llms').val(response.data.content || '');
			}
		});
	}

	$(function () {
		$('#adct-llms-add-rule').on('click', addSoldRule);
		$('#adct-llms-regenerate').on('click', regenerate);
		$('.adct-llms-preview-btn').on('click', function () {
			preview($(this).data('file'));
		});
	});
})(jQuery);
