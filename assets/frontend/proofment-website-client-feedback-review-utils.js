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
    var separator = path.indexOf('?') === -1 ? '?' : '&';
    return restUrl + path + separator + '_proofment_website_client_feedback_ts=' + String(Date.now());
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
