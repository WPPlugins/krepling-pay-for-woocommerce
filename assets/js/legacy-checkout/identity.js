(function (window, $) {
  var namespace = window.KreplingLegacyCheckout = window.KreplingLegacyCheckout || {};

  function createIdentityController(options) {
    var smartIdentifier = options.smartIdentifier;
    var ui = options.ui;
    var store = options.store;

    function bind() {
      if (smartIdentifier && smartIdentifier.selfManaged) {
        return;
      }

      var identifierInput = ui.elements.identifierInput;
      var identifierButton = ui.elements.identifierButton;
      var otpButton = ui.elements.otpButton;
      var otpResendButton = ui.elements.otpResendButton;

      if (identifierInput) {
        $(identifierInput)
          .off('.kreplingLegacyIdentity')
          .on('input.kreplingLegacyIdentity', function () {
            ui.clearIdentifierError();
            ui.clearIdentifierStatus();
            ui.hideVerified();

            if (store && typeof store.setState === 'function') {
              store.setState({
                signupMode: '',
                signupIdentifierPayload: null,
                signupEmailVerified: false,
                signupVerifiedEmail: '',
                signupOtpSent: false,
                signupLastOtpEmail: ''
              });
            }
          })
          .on('keydown.kreplingLegacyIdentity', function (event) {
            if (event.key === 'Enter') {
              event.preventDefault();
              smartIdentifier.handleLookupAndSendOtp();
            }
          });
      }

      if (identifierButton) {
        $(identifierButton)
          .off('.kreplingLegacyIdentity')
          .on('click.kreplingLegacyIdentity', function () {
            smartIdentifier.handleLookupAndSendOtp();
          });
      }

      if (otpButton) {
        $(otpButton)
          .off('.kreplingLegacyIdentity')
          .on('click.kreplingLegacyIdentity', function () {
            smartIdentifier.verifyOtp();
          });
      }

      if (otpResendButton) {
        $(otpResendButton)
          .off('.kreplingLegacyIdentity')
          .on('click.kreplingLegacyIdentity', function () {
            smartIdentifier.sendOtp();
          });
      }
    }

    return {
      bind: bind
    };
  }

  namespace.createIdentityController = createIdentityController;
})(window, window.jQuery);
