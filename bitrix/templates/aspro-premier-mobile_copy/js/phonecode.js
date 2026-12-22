$.fn.phonecode = function(params, callback){
	if($(this).length){
		$(this).each(function(){
			init(this, params, callback);
		});
	}

	function init(input, params, callback){
		var $input = $(input);
		var keyTimeOut = false;
		// Bitrix CUser::GeneratePhoneCode / TOTP phone codes are 6 digits.
		var smsCodeLength = 6;
		var lastCheckedCode = null;

		// Keys that do not change the input value — avoid re-POSTing the same code.
		var nonInputKeyCodes = {
			16: 1, 17: 1, 18: 1, 19: 1, 20: 1, 27: 1,
			33: 1, 34: 1, 35: 1, 36: 1, 37: 1, 38: 1, 39: 1, 40: 1,
			45: 1, 91: 1, 92: 1, 93: 1,
			112: 1, 113: 1, 114: 1, 115: 1, 116: 1, 117: 1,
			118: 1, 119: 1, 120: 1, 121: 1, 122: 1, 123: 1,
			144: 1, 145: 1
		};

		function scheduleCheck(el){
			if(keyTimeOut){
				clearTimeout(keyTimeOut);
			}
			keyTimeOut = setTimeout(function(){
				checkSmsCode(el);
			}, 50);
		}

		function checkSmsCode(el){
			var $el = $(el);
			var val = String($el.val() || '').trim();
			var $form = $el.closest('form');

			if(val.length !== smsCodeLength){
				lastCheckedCode = null;
				return;
			}

			if(
				val === lastCheckedCode ||
				!$form.length ||
				$form.find('button[type=submit].loadings').length
			){
				return;
			}

			lastCheckedCode = val;

			var data = {
				AUTH: params.AUTH,
				USER_ID: params.USER_ID,
				USER_LOGIN: params.USER_LOGIN,
				USER_PHONE_NUMBER: params.USER_PHONE_NUMBER,
				SMS_CODE: val,
			};

			$.ajax({
				url: arAsproOptions['SITE_DIR'] + 'ajax/check-phonecode.php',
				data: data,
				type: 'POST',
				success: function(response) {
					if(typeof callback === 'function'){
						callback(el, data, response);
					}
				},
			});
		}

		$input.bind({
			// not use keyup, because it is not work through teamviewer
			keydown: function(e){
				if(e.which == 255){
					return;
				}
				if(nonInputKeyCodes[e.which]){
					return;
				}

				scheduleCheck(this);
			},
			paste: function(){
				scheduleCheck(this);
			},
			cut: function(){
				scheduleCheck(this);
			},
			input: function(){
				scheduleCheck(this);
			}
		});

		checkSmsCode(input);
	}
}
