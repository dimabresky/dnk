(function () {
  "use strict";

  var state = {
    phone: "",
    sentPhone: "",
    confirmed: false,
    pending: false,
    timer: 0,
    popup: null,
    node: null,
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

  function addChecked(fields, nodes) {
    var i;
    for (i = 0; i < nodes.length; i++) {
      if (nodes[i].checked && nodes[i].name) {
        fields[nodes[i].name] = nodes[i].value;
      }
    }
  }

  function consentFields() {
    var fields = {};
    addChecked(fields, document.querySelectorAll(".bx-soa-cart-conditions input[type=checkbox]"));
    addChecked(fields, document.querySelectorAll('input[name="offer_order"]'));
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

  function showText(text) {
    state.node.querySelector("[data-role=text]").textContent = text || "";
  }

  function showError(text) {
    state.node.querySelector("[data-role=error]").textContent = text || "";
  }

  function lockResend(seconds) {
    var button = state.node.querySelector("[data-role=resend]");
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

  function saveOrder(component) {
    if (!component) {
      return;
    }
    if (typeof component.allowOrderSave === "function") {
      component.allowOrderSave();
    }
    component.doSaveAction();
  }

  function ensurePopup() {
    if (state.popup) {
      return state.popup;
    }
    var tpl = document.getElementById("dnk-checkout-sms");
    if (!tpl || !tpl.content) {
      return null;
    }

    state.node = tpl.content.cloneNode(true).firstElementChild;
    var confirmBtn = state.node.querySelector("[data-role=confirm]");
    var resendBtn = state.node.querySelector("[data-role=resend]");
    var codeInput = state.node.querySelector("[data-role=code]");
    confirmBtn.textContent = message("DNK_CHECKOUT_SMS_CONFIRM", "Подтвердить");
    resendBtn.textContent = message("DNK_CHECKOUT_SMS_RESEND", "Отправить код повторно");
    codeInput.setAttribute("placeholder", message("DNK_CHECKOUT_SMS_CODE", "Код из SMS"));
    codeInput.addEventListener("keydown", function (event) {
      if (event.key !== "Enter") {
        return;
      }
      event.preventDefault();
      saveOrder(BX.Sale && BX.Sale.OrderAjaxComponent);
    });
    confirmBtn.addEventListener("click", function () {
      saveOrder(BX.Sale && BX.Sale.OrderAjaxComponent);
    });
    resendBtn.addEventListener("click", function () {
      if (state.pending) {
        return;
      }
      state.sentPhone = "";
      var component = BX.Sale && BX.Sale.OrderAjaxComponent;
      if (component) {
        component.doSaveAction();
      }
    });

    state.popup = new BX.PopupWindow("dnk-checkout-sms-popup", null, {
      content: state.node,
      titleBar: message("DNK_CHECKOUT_SMS_TITLE", "Подтверждение телефона"),
      closeIcon: true,
      autoHide: false,
      overlay: true,
      width: Math.min(360, document.documentElement.clientWidth - 32),
    });
    return state.popup;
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

  function saveAfterRefresh(component, original) {
    if (
      typeof component.sendRequest !== "function" ||
      typeof component.refreshOrder !== "function" ||
      typeof component.endLoader !== "function" ||
      component.BXFormPosting === true
    ) {
      original.call(component);
      return;
    }

    // shortcut: исключение внутри refreshOrder не снимет хук, повторный пересчёт тогда не сохранит заказ сам — покупатель нажимает «Оформить» ещё раз.
    var previousRefresh = component.refreshOrder;
    var previousEnd = component.endLoader;
    var pending = null;
    var restored = false;
    var restore = function () {
      if (restored) {
        return;
      }
      restored = true;
      component.refreshOrder = previousRefresh;
      component.endLoader = previousEnd;
    };

    component.refreshOrder = function (result) {
      pending = result;
      previousRefresh.call(component, result);
    };
    component.endLoader = function () {
      var result = pending;
      previousEnd.call(component);
      restore();
      if (!result || result.error || !result.order || result.order.SHOW_AUTH) {
        return;
      }
      if (component.result) {
        component.result.IS_AUTHORIZED = true;
      }
      if (typeof component.allowOrderSave === "function") {
        component.allowOrderSave();
      }
      original.call(component);
    };
    component.sendRequest("refreshOrderAjax");
  }

  function authorize(component, result, phoneDigits) {
    state.confirmed = true;
    state.phone = phoneDigits;
    if (result.userId) {
      window.DNK_USER_ID = result.userId;
    }
    if (component.result) {
      component.result.IS_AUTHORIZED = true;
    }
    var form = BX("bx-soa-order-form");
    var sessidInput = form && form.querySelector("input[name=sessid]");
    if (sessidInput && result.sessid) {
      sessidInput.value = result.sessid;
    }
    if (state.popup) {
      state.popup.close();
    }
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
    if (!ensurePopup()) {
      return;
    }

    var phone = phoneInput ? phoneInput.value.trim() : "";
    var phoneDigits = digits(phone);
    if (!phoneInput || phoneDigits.length < 9) {
      showText("");
      showError(message("DNK_CHECKOUT_SMS_NEED_PHONE", "Укажите номер телефона."));
      state.popup.show();
      return;
    }

    if (state.confirmed && state.phone === phoneDigits) {
      return original.call(component);
    }
    state.confirmed = false;

    var payerInput = propInput(component, { USER_PROPS: "Y", IS_PAYER: "Y" });
    var codeInput = state.node.querySelector("[data-role=code]");
    var code = codeInput.value.trim();

    if (state.sentPhone === phoneDigits) {
      if (!code) {
        showError("");
        state.popup.show();
        codeInput.focus();
        return;
      }
      showError("");
      post(
        component,
        Object.assign({ action: "confirm", phone: phone, code: code }, consents),
        function (result) {
          if (result.success && result.userId) {
            authorize(component, result, phoneDigits);
            saveAfterRefresh(component, original);
            return;
          }
          showError(result.error || message("DNK_CHECKOUT_SMS_CODE_INVALID", "Неверный или просроченный код."));
          state.popup.show();
          codeInput.focus();
        },
        function () {
          showError(message("DNK_CHECKOUT_SMS_CODE_INVALID", "Неверный или просроченный код."));
          state.popup.show();
        }
      );
      return;
    }

    showError("");
    post(
      component,
      Object.assign(
        { action: "send", phone: phone, name: payerInput ? payerInput.value.trim() : "" },
        consents
      ),
      function (result) {
        if (result.alreadyAuthorized) {
          authorize(component, result, phoneDigits);
          saveAfterRefresh(component, original);
          return;
        }
        if (!result.success) {
          showText("");
          showError(result.error || message("DNK_CHECKOUT_SMS_SEND_FAIL", "Не удалось отправить SMS. Попробуйте ещё раз."));
          state.popup.show();
          return;
        }
        state.sentPhone = phoneDigits;
        codeInput.value = "";
        showText(
          result.phoneMasked
            ? message("DNK_CHECKOUT_SMS_TEXT", "Введите код из SMS, чтобы оформить заказ.") + " " + result.phoneMasked
            : message("DNK_CHECKOUT_SMS_TEXT", "Введите код из SMS, чтобы оформить заказ.")
        );
        lockResend(result.resendInterval || 60);
        state.popup.show();
        codeInput.focus();
      },
      function () {
        showText("");
        showError(message("DNK_CHECKOUT_SMS_SEND_FAIL", "Не удалось отправить SMS. Попробуйте ещё раз."));
        state.popup.show();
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
