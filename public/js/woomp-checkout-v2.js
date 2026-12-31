/**
 * 新版一頁式結帳（issue #194）：手機摘要收合、摘要裡改數量／移除、折價券、先選運送方式。
 * 改完都觸發 WooCommerce 原本的 update_checkout。
 */
( function ( $ ) {
	'use strict';

	if ( typeof wc_checkout_params === 'undefined' || typeof woompCheckoutV2 === 'undefined' ) {
		return;
	}

	var $body = $( document.body );
	var params = woompCheckoutV2;
	var busy = false;

	// ---- 手機：訂單摘要收合 ----
	function setSummaryOpen( $aside, open ) {
		var $btn = $aside.find( '.woomp-co__toggle' );
		$aside.toggleClass( 'is-open', open );
		$btn.attr( 'aria-expanded', open ? 'true' : 'false' );
		$btn.find( '.woomp-co__toggle-label' ).text( open ? params.i18n.hide : params.i18n.show );
	}

	$body.on( 'click', '.woomp-co__toggle', function () {
		var $aside = $( this ).closest( '.woomp-co__aside' );
		setSummaryOpen( $aside, ! $aside.hasClass( 'is-open' ) );
	} );

	// 離島超商不能寄送的說明（WooMP_Island_Shipping）請顧客改選運送方式：運送方式在摘要裡時，展開一次讓顧客找得到。
	// 說明還在時不重複展開，顧客手動收合才能維持；說明消失後再出現才會再展開。
	var islandCvsShown = false;
	function openSummaryForIslandCvs( html ) {
		var shown = String( html || '' ).indexOf( 'woomp_island_cvs' ) !== -1;
		if ( shown && ! islandCvsShown ) {
			var $aside = $( '.woomp-co__aside' );
			if ( $aside.find( '[name^="shipping_method"]' ).length ) {
				setSummaryOpen( $aside, true );
			}
		}
		return shown;
	}
	$body.on( 'updated_checkout', function ( e, data ) {
		if ( data && data.result ) {
			islandCvsShown = openSummaryForIslandCvs( data.messages );
		}
	} );
	$body.on( 'checkout_error', function ( e, html ) {
		islandCvsShown = openSummaryForIslandCvs( html ) || islandCvsShown;
	} );

	$body.on( 'updated_checkout', function () {
		// 總金額更新後，同步到手機收合列
		var $total = $( '.woomp-sum__totals tr.woomp-sum__total td' ).first();
		if ( $total.length ) {
			$( '.woomp-co__toggle-total' ).html( $total.html() );
		}
		$( '.woomp-sum' ).removeClass( 'is-busy' );
	} );

	// ---- 數量、移除 ----
	function showSummaryError( message ) {
		var $msg = $( '.woomp-co__coupon-msg' );
		if ( $msg.length ) {
			$msg.removeClass( 'is-ok' ).addClass( 'is-error' ).text( message );
		} else {
			window.alert( message ); // eslint-disable-line no-alert
		}
	}

	function setQty( key, qty ) {
		if ( busy || ! key ) {
			return;
		}
		busy = true;
		$( '.woomp-sum' ).addClass( 'is-busy' );
		$.post( params.qtyUrl, { security: params.qtyNonce, key: key, qty: qty } )
			.done( function ( res ) {
				if ( res && res.success && res.data && res.data.empty ) {
					window.location.reload();
					return;
				}
				$body.trigger( 'update_checkout', { update_shipping_method: false } );
			} )
			.fail( function ( xhr ) {
				var message = xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message;
				showSummaryError( message || params.i18n.qtyError );
				$body.trigger( 'update_checkout', { update_shipping_method: false } );
			} )
			.always( function () {
				busy = false;
			} );
	}

	$body.on( 'click', '.woomp-step__btn', function () {
		if ( busy ) {
			return;
		}
		var $btn = $( this );
		var $row = $btn.closest( '.woomp-sum__item' );
		var $step = $btn.closest( '.woomp-step' );
		var cur = parseInt( $step.find( '.woomp-step__val' ).text(), 10 ) || 1;
		var max = parseInt( $step.attr( 'data-max' ), 10 ) || 0;
		var next = cur + parseInt( $btn.attr( 'data-d' ), 10 );
		if ( next < 1 || ( max > 0 && next > max ) ) {
			return;
		}
		$step.find( '.woomp-step__val' ).text( next );
		setQty( $row.attr( 'data-key' ), next );
	} );

	$body.on( 'click', '.woomp-sum__remove', function () {
		setQty( $( this ).closest( '.woomp-sum__item' ).attr( 'data-key' ), 0 );
	} );

	// ---- 折價券（WooCommerce 原本的 apply_coupon） ----
	function applyCoupon() {
		var $input = $( '#woomp-coupon-code' );
		var $msg = $( '.woomp-co__coupon-msg' );
		var code = String( $input.val() || '' ).trim();
		if ( ! code || busy ) {
			return;
		}
		busy = true;
		$msg.removeClass( 'is-error is-ok' ).empty();
		$.ajax( {
			type: 'POST',
			url: wc_checkout_params.wc_ajax_url.toString().replace( '%%endpoint%%', 'apply_coupon' ),
			data: {
				security: wc_checkout_params.apply_coupon_nonce,
				coupon_code: code,
				billing_email: $( 'form.checkout' ).find( 'input[name="billing_email"]' ).val()
			},
			dataType: 'html'
		} )
			.done( function ( html ) {
				var isError = html.indexOf( 'woocommerce-error' ) !== -1 || html.indexOf( 'is-error' ) !== -1;
				$msg.addClass( isError ? 'is-error' : 'is-ok' ).text( $( '<div>' ).html( html ).text().trim() );
				if ( ! isError ) {
					$input.val( '' );
				}
				$body.trigger( 'applied_coupon_in_checkout', [ code ] );
				$body.trigger( 'update_checkout', { update_shipping_method: false } );
			} )
			.always( function () {
				busy = false;
			} );
	}
	$body.on( 'click', '.woomp-co__coupon-apply', applyCoupon );
	// 在折價券欄按 Enter 只套用折價券，不送出整張訂單
	$body.on( 'keydown', '#woomp-coupon-code', function ( e ) {
		if ( e.key === 'Enter' || e.keyCode === 13 ) {
			e.preventDefault();
			e.stopPropagation();
			applyCoupon();
		}
	} );
	$body.on( 'removed_coupon_in_checkout', function () {
		$( '.woomp-co__coupon-msg' ).removeClass( 'is-error is-ok' ).empty();
	} );

	// ---- 先選運送方式：依運送方式顯示收件地址或門市說明 ----
	if ( params.shipFirst ) {
		var $form = $( 'form.checkout.woomp-co' );
		var needsAtLoad = $( '.woomp-co__ship' ).attr( 'data-needs' ) === '1';

		var kindOf = function ( rate ) {
			// 優先用伺服器的分類（含 woomp_checkout_v2_shipping_kind filter），找不到才用同樣規則判斷
			var kinds = {};
			try {
				kinds = JSON.parse( $( '.woomp-co__ship' ).attr( 'data-kinds' ) || '{}' ) || {};
			} catch ( err ) {
				kinds = {};
			}
			if ( Object.prototype.hasOwnProperty.call( kinds, String( rate ) ) ) {
				return kinds[ String( rate ) ];
			}
			var id = String( rate || '' ).split( ':' )[ 0 ];
			if ( /cvs|c2c/i.test( id ) ) {
				return 'cvs';
			}
			if ( id === 'local_pickup' || id === 'pickup_location' ) {
				return 'pickup';
			}
			return 'home';
		};

		var syncShipMode = function () {
			var $picked = $( '.woomp-co__ship' ).find( 'input[name^="shipping_method"]:checked, input[name^="shipping_method"][type="hidden"], select.shipping_method' ).first();
			var mode = needsAtLoad ? ( $picked.length ? kindOf( $picked.val() ) : 'home' ) : 'none';
			$form.attr( 'data-ship-mode', mode );
			// 門市自取不用運送地址：取消「運送到不同地址」，避免隱藏的必填欄位擋住送出
			if ( mode === 'pickup' ) {
				var $diff = $( '#ship-to-different-address-checkbox' );
				if ( $diff.prop( 'checked' ) ) {
					$diff.prop( 'checked', false ).trigger( 'change' );
				}
			}
		};

		syncShipMode();
		$body.on( 'change', '.woomp-co__ship input[name^="shipping_method"], .woomp-co__ship select.shipping_method', syncShipMode );
		$body.on( 'updated_checkout', function () {
			// 摘要裡刪掉實體商品、只剩虛擬商品（或反過來）時，整頁重畫比較單純
			var needsNow = $( '.woomp-co__ship' ).attr( 'data-needs' ) === '1';
			if ( $( '.woomp-co__ship' ).length && needsNow !== needsAtLoad ) {
				window.location.reload();
				return;
			}
			syncShipMode();
		} );
	}
} )( jQuery );
