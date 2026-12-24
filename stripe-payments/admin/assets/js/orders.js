jQuery(function ($) {
	// Delegate because failed or canceled actions restore the status cell's HTML.
	$(document).on('click', 'a.asp-order-action', function (e) {
		e.preventDefault();
		var order_id = $(this).data('order-id');
		var nonce = $(this).data('nonce');
		var action = $(this).data('action');
		var confirm_msg = action === 'accept' ? aspOrdersVars.str.confirmAccept :
			(action === 'confirm' ? aspOrdersVars.str.confirmCapture : aspOrdersVars.str.confirmCancel);
		if (!window.confirm(confirm_msg.replace('%s', order_id))) {
			return;
		}
		var status_td = $(this).closest('td');
		var status_html = status_td.html();
		var ajax_action = action === 'accept' ? 'asp_order_accept' : 'asp_order_capture_' + action;

		function submitOrderAction(withoutStock) {
			status_td.html('<span class="spinner is-active" style="float: left;"></span>');
			$.ajax({
				url: ajaxurl,
				type: 'post',
				data: { action: ajax_action, order_id: order_id, nonce: nonce, without_stock: withoutStock ? '1' : '0' }
			}).done(function (data) {
				// The server tests inventory atomically. Only an explicit second confirmation
				// authorizes fulfillment without deduction, and the retry checks inventory again.
				if (action === 'accept' && data.confirm_without_stock && !withoutStock) {
					if (window.confirm(aspOrdersVars.str.confirmWithoutStock)) {
						submitOrderAction(true);
					} else {
						status_td.html(status_html);
					}
					return;
				}
				if (!data.success) {
					window.alert(data.err_msg || aspOrdersVars.str.errorOccurred);
				}
				if (data.success && action === 'accept') {
					window.alert(aspOrdersVars.str.fulfillmentSuccess.replace('%s', order_id));
					window.location.reload();
					return;
				}
				status_td.html(data.order_status || status_html);
			}).fail(function () {
				window.alert(aspOrdersVars.str.errorOccurred);
				status_td.html(status_html);
			});
		}
		submitOrderAction(false);
	});
});
