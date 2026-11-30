// The sign-in popup of Swagger UI lands here with ?code=…&state=… (or
// ?error=…). Hand the code to the opener, which exchanges it at /oauth/token
// with the PKCE verifier. Unlike Swagger UI's own page, a changed state is an
// error, not a warning.
(function () {
  'use strict';
  var oauth2 = window.opener && window.opener.swaggerUIRedirectOauth2;
  if (!oauth2) {
    document.body.textContent = 'Open this page through "Authorize" in Swagger UI.';
    return;
  }

  var params = new URLSearchParams(window.location.search);
  var fail = function (message) {
    oauth2.errCb({ authId: oauth2.auth.name, source: 'auth', level: 'error', message: message });
  };

  if (params.get('state') !== oauth2.state) {
    fail('[Authorization failed]: the state returned by the server does not match.');
  } else if (params.get('code')) {
    delete oauth2.state;
    oauth2.auth.code = params.get('code');
    oauth2.callback({ auth: oauth2.auth, redirectUrl: oauth2.redirectUrl });
  } else {
    var error = params.get('error');
    fail(error
      ? '[' + error + ']: ' + (params.get('error_description') || 'no code received.')
      : '[Authorization failed]: no code received.');
  }
  window.close();
})();
