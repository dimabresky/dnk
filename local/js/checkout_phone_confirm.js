(function () {
  "use strict";

  var state = {
    phone: "",
    sentPhone: "",
    confirmed: false,
    pending: false,
    timer: 0,
  };

  function message(code, fallback) {
    var value = typeof BX.message === "function" ? BX.message(code) : "";
    return value || fallback;
  }

  function digits(value) {
    return String(value || "").replace(/\D+/g, "");
  }

  function enabled(component) {
    return (
      component &&
      component.params &&
      component.params.CONFIRM_PHONE_BY_SMS === "Y" &&
      window.DNK_CHECKOUT_PHONE_AUTH === true
    );
  }

  function consentFields() {
    var nodes = document.querySelectorAll(".bx-soa-cart-conditions input[type=checkbox]");
    var fields = {};
    var i;
    for (i = 0; i < nodes.length; i++) {
      if (!nodes[i].checked) {
        return null;
      }
      if (nodes[i].name) {
        fields[nodes[i].name] = nodes[i].value;
      }
    }
    return fields;
  }

  function propInput(component, filter) {
    if (!component || typeof component.getPropByFilter !== "function") {
      return null;
    }
    var prop = component.getPropByFilter(filter);
    if (!prop || !prop.ID) {
      return null;
    }
    return document.querySelector('input[name="ORDER_PROP_' + prop.ID + '"]');
  }

  function ensureBlock(input) {
    var host = input.closest(".soa-property-container") || input.parentNode;
    var block = host.querySelector(".dnk-checkout-sms");
    if (block) {
      return block;
    }

    block = document.createElement("div");
    block.className = "dnk-checkout-sms";
    block.innerHTML =
      '<div class="dnk-checkout-sms__title"></div>' +
      '<p class="dnk-checkout-sms__text"></p>' +
      '<div class="dnk-checkout-sms__row">' +
      '<input class="form-control" type="text" name="dnk_checkout_sms_code" inputmode="numeric" autocomplete="one-time-code" maxlength="8">' +
      '<button type="button" class="btn btn-default" data-role="resend"></button>' +
      "</div>" +
      '<div class="dnk-checkout-sms__error" data-role="error"></div>';
    host.appendChild(block);

    var resend = block.querySelector("[data-role=resend]");
    resend.textContent = message("DNK_CHECKOUT_SMS_RESEND", "Отправить код повторно");
    resend.addEventListener("click", function (event) {
      event.preventDefault();
      state.sentPhone = "";
      var component = BX.Sale && BX.Sale.OrderAjaxComponent;
      if (component) {
        component.doSaveAction();
      }
    });

    block.querySelector('input[name="dnk_checkout_sms_code"]').addEventListener("keydown", function (event) {
      if (event.key !== "Enter") {
        return;
      }
      event.preventDefault();
      var component = BX.Sale && BX.Sale.OrderAjaxComponent;
      if (!component) {
        return;
      }
      if (typeof component.allowOrderSave === "function") {
        component.allowOrderSave();
      }
      component.doSaveAction();
    });

    return block;
  }

  function showError(block, text) {
    var node = block.querySelector("[data-role=error]");
    node.textContent = text || "";
  }

  function lockResend(block, seconds) {
    var button = block.querySelector("[data-role=resend]");
    window.clearInterval(state.timer);
    var left = seconds > 0 ? seconds : 0;
    var label = message("DNK_CHECKOUT_SMS_RESEND", "Отправить код повторно");
    var tick = function () {
      button.disabled = left > 0;
      button.textContent = left > 0 ? label + " (" + left + ")" : label;
      if (left <= 0) {
        window.clearInterval(state.timer);
      }
      left -= 1;
    };
    tick();
    state.timer = window.setInterval(tick, 1000);
  }

  function post(component, fields, onSuccess, onError) {
    state.pending = true;
    BX.ajax({
      url: "/local/ajax/checkout_phone_confirm.php",
      method: "POST",
      dataType: "json",
      data: Object.assign(
        {
          sessid: BX.bitrix_sessid(),
          signedParamsString: component.signedParamsString,
        },
        fields
      ),
      onsuccess: function (result) {
        state.pending = false;
        onSuccess(result || {});
      },
      onfailure: function () {
        state.pending = false;
        onError();
      },
    });
  }

  function handle(component, original) {
    if (state.pending) {
      return;
    }

    if (component.result && component.result.IS_AUTHORIZED) {
      return original.call(component);
    }

    var consents = consentFields();
    var phoneInput = propInput(component, { USER_PROPS: "Y", IS_PHONE: "Y" });
    if (consents === null) {
      if (phoneInput) {
        showError(ensureBlock(phoneInput), message("DNK_CHECKOUT_SMS_CONSENT", "Подтвердите согласия перед отправкой SMS."));
      }
      return;
    }
    var phone = phoneInput ? phoneInput.value.trim() : "";
    var phoneDigits = digits(phone);
    if (!phoneInput || phoneDigits.length < 9) {
      if (phoneInput) {
        var early = ensureBlock(phoneInput);
        showError(early, message("DNK_CHECKOUT_SMS_NEED_PHONE", "Укажите номер телефона."));
      }
      return;
    }

    if (state.confirmed && state.phone === phoneDigits) {
      return original.call(component);
    }
    state.confirmed = false;

    var payerInput = propInput(component, { USER_PROPS: "Y", IS_PAYER: "Y" });
    var block = ensureBlock(phoneInput);
    var codeInput = block.querySelector('input[name="dnk_checkout_sms_code"]');
    var code = codeInput.value.trim();
    block.querySelector(".dnk-checkout-sms__title").textContent = message(
      "DNK_CHECKOUT_SMS_TITLE",
      "Подтверждение телефона"
    );

    if (code && state.sentPhone === phoneDigits) {
      showError(block, "");
      post(
        component,
        Object.assign({ action: "confirm", phone: phone, code: code }, consents),
        function (result) {
          if (result.success && result.userId) {
            state.confirmed = true;
            state.phone = phoneDigits;
            window.DNK_USER_ID = result.userId;
            if (component.result) {
              component.result.IS_AUTHORIZED = true;
            }
            var form = BX("bx-soa-order-form");
            var sessidInput = form && form.querySelector("input[name=sessid]");
            if (sessidInput && result.sessid) {
              sessidInput.value = result.sessid;
            }
            original.call(component);
            return;
          }
          showError(block, result.error || message("DNK_CHECKOUT_SMS_CODE_INVALID", "Неверный или просроченный код."));
          codeInput.focus();
        },
        function () {
          showError(block, message("DNK_CHECKOUT_SMS_CODE_INVALID", "Неверный или просроченный код."));
        }
      );
      return;
    }

    showError(block, "");
    post(
      component,
      Object.assign(
        { action: "send", phone: phone, name: payerInput ? payerInput.value.trim() : "" },
        consents
      ),
      function (result) {
        if (result.alreadyAuthorized) {
          state.confirmed = true;
          state.phone = phoneDigits;
          if (component.result) {
            component.result.IS_AUTHORIZED = true;
          }
          original.call(component);
          return;
        }
        if (!result.success) {
          showError(block, result.error || message("DNK_CHECKOUT_SMS_SEND_FAIL", "Не удалось отправить SMS. Попробуйте ещё раз."));
          return;
        }
        state.sentPhone = phoneDigits;
        codeInput.value = "";
        block.querySelector(".dnk-checkout-sms__text").textContent = result.phoneMasked
          ? message("DNK_CHECKOUT_SMS_TEXT", "Введите код из SMS, чтобы оформить заказ.") + " " + result.phoneMasked
          : message("DNK_CHECKOUT_SMS_TEXT", "Введите код из SMS, чтобы оформить заказ.");
        lockResend(block, result.resendInterval || 60);
        codeInput.focus();
        if (typeof block.scrollIntoView === "function") {
          block.scrollIntoView(false);
        }
      },
      function () {
        showError(block, message("DNK_CHECKOUT_SMS_SEND_FAIL", "Не удалось отправить SMS. Попробуйте ещё раз."));
      }
    );
  }

  function attach(component) {
    if (!component || component.__dnkPhoneConfirm || !enabled(component)) {
      return;
    }
    component.__dnkPhoneConfirm = true;
    var original = component.doSaveAction;
    component.doSaveAction = function () {
      if (!enabled(component)) {
        return original.call(component);
      }
      return handle(component, original);
    };
  }

  window.DNKCheckoutPhoneConfirm = { attach: attach };

  if (window.DNKCheckoutPhoneConfirmQueue) {
    attach(window.DNKCheckoutPhoneConfirmQueue);
  }
})();
