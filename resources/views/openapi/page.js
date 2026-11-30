// Swagger UI over this deployment's OpenAPI documents (dropdown top right).
// "Authorize" signs in through /oauth/authorize with PKCE as a public client.
(function () {
  'use strict';
  var root = document.getElementById('swagger-ui');
  var config = JSON.parse(root.getAttribute('data-config'));

  var ui = SwaggerUIBundle({
    domNode: root,
    urls: config.urls,
    'urls.primaryName': 'api',
    presets: [SwaggerUIBundle.presets.apis, SwaggerUIStandalonePreset],
    plugins: [SwaggerUIBundle.plugins.DownloadUrl],
    layout: 'StandaloneLayout',
    deepLinking: true,
    oauth2RedirectUrl: config.redirectUrl,
    validatorUrl: null,
    // The token stays in memory: a reload means signing in again.
    persistAuthorization: false,
  });

  ui.initOAuth({
    clientId: config.clientId,
    appName: 'Swagger UI (development)',
    usePkceWithAuthorizationCodeGrant: true,
  });
})();
