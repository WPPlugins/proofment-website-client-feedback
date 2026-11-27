/**
 * proofment-website-client-feedback-review-api.js
 *
 * Small REST API helper for the frontend review layer.
 *
 * License: GPL-2.0-or-later
 */
(function () {
  'use strict';

  var modules = window.ProofmentWebsiteClientFeedbackReviewModules = window.ProofmentWebsiteClientFeedbackReviewModules || {};

  modules.createApi = function (cfg, utils) {
    cfg = cfg || {};
    utils = utils || {};

    function freshUrl(path) {
      if (utils.freshUrl) {
        return utils.freshUrl(cfg.restUrl, path);
      }
      var separator = path.indexOf('?') === -1 ? '?' : '&';
      return cfg.restUrl + path + separator + '_proofment_website_client_feedback_ts=' + String(Date.now());
    }

    function request(path, method, payload) {
      if (!cfg.reviewerSecret) {
        return Promise.reject(new Error('Proofment request failed'));
      }
      payload = payload || {};
      payload.reviewer_secret = cfg.reviewerSecret;
      payload.current_url = window.location.href;
      var headers = { 'Content-Type': 'application/json' };
      if (cfg.restNonce) {
        headers['X-WP-Nonce'] = cfg.restNonce;
      }
      return window.fetch(freshUrl(path), {
        method: method || 'POST',
        cache: 'no-store',
        credentials: 'same-origin',
        headers: headers,
        body: JSON.stringify(payload)
      }).then(function (res) {
        if (res.ok) return res.json();
        return res.json().catch(function () { return {}; }).then(function (body) {
          var message = body && body.message ? String(body.message) : 'Proofment request failed';
          throw new Error(message);
        });
      });
    }

    function comments(updatedSince, page) {
      var path = 'comments?current_url=' + encodeURIComponent(window.location.href) +
        '&sync=1&page=' + (page || 1);
      var target = new URL(window.location.href).searchParams.get('proofment_comment');
      if (target) path += '&include_comment=' + encodeURIComponent(target);

      var headers = { 'X-Proofment-Reviewer': cfg.reviewerSecret };
      if (cfg.restNonce) {
        headers['X-WP-Nonce'] = cfg.restNonce;
      }

      return window.fetch(freshUrl(path), {
        credentials: 'same-origin',
        cache: 'no-store',
        headers: headers
      }).then(function (res) {
        if (!res.ok) throw new Error('Proofment request failed');
        return res.json();
      });
    }

    return {
      request: request,
      comments: comments
    };
  };
})();
