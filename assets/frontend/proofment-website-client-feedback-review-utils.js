/**
 * proofment-website-client-feedback-review-utils.js
 *
 * Shared frontend utility helpers for escaping, URLs, and viewport calculations.
 *
 * License: GPL-2.0-or-later
 */
(function () {
  'use strict';

  var modules = window.ProofmentWebsiteClientFeedbackReviewModules = window.ProofmentWebsiteClientFeedbackReviewModules || {};

  function escapeHtml(value) {
    return String(value || '').replace(/[&<>"']/g, function (m) {
      return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' })[m];
    });
  }

  function escapeAttr(value) {
    return escapeHtml(value).replace(/"/g, '&quot;');
  }

  function freshUrl(restUrl, path) {
    var parts = path.split('?');
    var url = new URL(restUrl, window.location.href);
    if (url.searchParams.has('rest_route')) {
      url.searchParams.set('rest_route', url.searchParams.get('rest_route') + parts[0]);
    } else {
      url.pathname += parts[0];
    }
    new URLSearchParams(parts.slice(1).join('?')).forEach(function (value, key) { url.searchParams.append(key, value); });
    url.searchParams.set('_proofment_website_client_feedback_ts', String(Date.now()));
    return url.toString();
  }

  function clampViewport(value, min, max) {
    if (!isFinite(value)) return min;
    return Math.max(min, Math.min(max, value));
  }

  modules.utils = {
    escapeHtml: escapeHtml,
    escapeAttr: escapeAttr,
    freshUrl: freshUrl,
    clampViewport: clampViewport
  };
})();
