/**
 * proofment-website-client-feedback-review-sync.js
 *
 * Comment polling and incremental state merge helpers for active review sessions.
 *
 * License: GPL-2.0-or-later
 */
(function () {
  'use strict';

  var modules = window.ProofmentWebsiteClientFeedbackReviewModules = window.ProofmentWebsiteClientFeedbackReviewModules || {};

  modules.createSyncManager = function (options) {
    options = options || {};

    var state = options.state;
    var getComments = options.getComments;
    var assignCommentNumbers = options.assignCommentNumbers;
    var renderState = options.renderState;
    var derivePageCounts = options.derivePageCounts;
    var pollInterval = options.pollInterval || 12000;
    var livePoll = 0;
    var inFlight = false;
    var queuedOptions = null;

    function mergeComments(comments) {
      var byId = {};
      (state.comments || []).forEach(function (comment) {
        byId[String(comment.comment_id)] = comment;
      });
      (comments || []).forEach(function (comment) {
        byId[String(comment.comment_id)] = comment;
      });
      state.comments = Object.keys(byId).map(function (id) {
        return byId[id];
      });
    }

    function loadComments(loadOptions) {
      loadOptions = loadOptions || {};
      if (inFlight) {
        queuedOptions = mergeLoadOptions(queuedOptions, loadOptions);
        return Promise.resolve();
      }

      inFlight = true;
      var useDelta = !!state.lastCommentsSync && !loadOptions.fullRefresh;

      return getComments(useDelta ? state.lastCommentsSync : '').then(function (response) {
        var comments = Array.isArray(response) ? response : (Array.isArray(response.comments) ? response.comments : []);

        if (!Array.isArray(response) && response.partial) {
          mergeComments(comments);
        } else {
          state.comments = comments;
        }

        if (!Array.isArray(response)) {
          state.pageApproval = response.approval || null;
          state.pageCounts = response.counts || state.pageCounts;
          if (response.server_time) {
            state.lastCommentsSync = response.server_time;
          }
        } else {
          state.pageApproval = null;
          state.pageCounts = derivePageCounts(state.comments);
        }

        assignCommentNumbers();
        renderState(loadOptions);
      }).then(function (result) {
        inFlight = false;
        flushQueue();
        return result;
      }, function (error) {
        inFlight = false;
        flushQueue();
        throw error;
      });
    }

    function flushQueue() {
      if (!queuedOptions) {
        return;
      }

      var nextOptions = queuedOptions;
      queuedOptions = null;
      loadComments(nextOptions);
    }

    function mergeLoadOptions(existing, incoming) {
      existing = existing || {};
      incoming = incoming || {};

      return {
        force: !!(existing.force || incoming.force),
        fullRefresh: !!(existing.fullRefresh || incoming.fullRefresh),
        forcePanel: !!(existing.forcePanel || incoming.forcePanel)
      };
    }

    function tick() {
      if (document.hidden) {
        return;
      }
      loadComments();
    }

    function start() {
      if (livePoll) return;
      livePoll = window.setInterval(tick, pollInterval);
      document.addEventListener('visibilitychange', handleVisibilityChange);
    }

    function stop() {
      if (livePoll) {
        window.clearInterval(livePoll);
        livePoll = 0;
      }
      document.removeEventListener('visibilitychange', handleVisibilityChange);
    }

    function handleVisibilityChange() {
      if (!document.hidden) {
        loadComments({ forcePanel: true });
      }
    }

    return {
      loadComments: loadComments,
      start: start,
      stop: stop
    };
  };
})();
