/**
 * admin.js
 *
 * Admin screen interactions for review rounds, comments, filters, and copy actions.
 *
 * License: GPL-2.0-or-later
 */
(function () {
  'use strict';

  var cfg = window.ProofmentWebsiteClientFeedbackAdmin || {};

  function syncRoundForm(expiration, customDate) {
    expiration = expiration || document.querySelector('[data-proofment-website-client-feedback-expiration]');
    customDate = customDate || document.querySelector('[data-proofment-website-client-feedback-custom-date]');
    if (expiration && customDate) {
      customDate.hidden = expiration.value !== 'custom';
      customDate.querySelector('input').required = !customDate.hidden;
    }
  }

  function initRoundForm() {
    var expiration = document.querySelector('[data-proofment-website-client-feedback-expiration]');
    var customDate = document.querySelector('[data-proofment-website-client-feedback-custom-date]');

    if (expiration) {
      expiration.addEventListener('change', function () {
        syncRoundForm(expiration, customDate);
      });
    }

    syncRoundForm(expiration, customDate);
  }

  function initCopyButtons() {
    document.addEventListener('click', function (event) {
      var commentButton = event.target.closest('[data-copy-comment-url]');
      if (commentButton) {
        var commentUrl;
        try {
          commentUrl = new URL(commentButton.getAttribute('data-copy-comment-url'), window.location.href);
          if (commentUrl.origin !== window.location.origin) throw new Error('invalid');
          ['proofment', 'proofment_website_client_feedback_review', 'proofment_website_client_feedback_admin_comment', 'proofment_comment'].forEach(function (key) { commentUrl.searchParams.delete(key); });
          commentUrl.searchParams.set('proofment_comment', commentButton.getAttribute('data-copy-comment-id'));
        } catch (e) { return; }
        var link = commentUrl.toString();
        var manual = function () { window.prompt('Copy this comment link:', link); };
        if (!navigator.clipboard || !window.isSecureContext) { manual(); return; }
        navigator.clipboard.writeText(link).then(function () {
          var label = commentButton.textContent;
          commentButton.textContent = 'Copied';
          window.setTimeout(function () { commentButton.textContent = label; }, 2500);
        }).catch(manual);
        return;
      }
      var button = event.target.closest('.proofment-website-client-feedback-copy');
      if (!button) {
        return;
      }
      var input = button.parentElement.querySelector('input');
      if (!input) {
        return;
      }

      input.select();
      input.setSelectionRange(0, input.value.length);

      copyText(input.value).then(function (copied) {
        var status = button.parentElement.querySelector('[data-proofment-website-client-feedback-copy-status]');
        var success = cfg.strings && cfg.strings.copySuccess ? cfg.strings.copySuccess : 'Copied';
        var failure = cfg.strings && cfg.strings.copyFailure ? cfg.strings.copyFailure : 'Select and copy';
        var label = copied ? success : failure;

        button.textContent = label;
        if (status) {
          status.textContent = label;
        }

        window.setTimeout(function () {
          button.textContent = cfg.strings && cfg.strings.copyLink ? cfg.strings.copyLink : 'Copy link';
          if (status) {
            status.textContent = '';
          }
        }, 2500);
      });
    });
  }

  function copyText(value) {
    if (navigator.clipboard && window.isSecureContext) {
      return navigator.clipboard.writeText(value).then(function () {
        return true;
      }).catch(function () {
        return fallbackCopy();
      });
    }

    return Promise.resolve(fallbackCopy());
  }

  function fallbackCopy() {
    try {
      return document.execCommand('copy');
    } catch (e) {
      return false;
    }
  }

  function initAdminCommentsSync() {
    if (!cfg.commentsPage || !cfg.canManage || !cfg.restUrl || !cfg.restNonce) {
      return;
    }

    var board = document.querySelector('[data-proofment-website-client-feedback-admin-comments]');
    if (!board) {
      return;
    }

    var openStack = board.querySelector('[data-proofment-website-client-feedback-open-stack]');
    var resolvedStack = board.querySelector('[data-proofment-website-client-feedback-resolved-stack]');
    var openCount = board.querySelector('[data-proofment-website-client-feedback-open-count]');
    var resolvedCount = board.querySelector('[data-proofment-website-client-feedback-resolved-count]');

    if (!openStack || !resolvedStack || !openCount || !resolvedCount) {
      return;
    }

    var state = {
      comments: [],
      lastSync: board.getAttribute('data-last-sync') || '',
      inFlight: false,
      pending: false,
      pendingFullRefresh: false,
      pollHandle: 0
    };

    function requestUrl(updatedSince) {
      var params = new URLSearchParams();
      params.set('sync', '1');
      params.set('session_id', board.getAttribute('data-session-id') || '0');

      var status = board.getAttribute('data-status') || '';
      var type = board.getAttribute('data-type') || '';
      var priority = board.getAttribute('data-priority') || '';
      var search = board.getAttribute('data-search') || '';

      if (status) params.set('status', status);
      if (type) params.set('type', type);
      if (priority) params.set('priority', priority);
      if (search) params.set('s', search);
      params.set('page', board.dataset.page || '1');

      var url = new URL(cfg.restUrl, window.location.href);
      if (url.searchParams.has('rest_route')) {
        url.searchParams.set('rest_route', url.searchParams.get('rest_route') + 'admin/comments');
      } else {
        url.pathname += 'admin/comments';
      }
      params.forEach(function (value, key) { url.searchParams.append(key, value); });
      return url.toString();
    }

    function requestComments(updatedSince) {
      return window.fetch(requestUrl(updatedSince), {
        credentials: 'same-origin',
        cache: 'no-store',
        headers: {
          'X-WP-Nonce': cfg.restNonce
        }
      }).then(function (response) {
        if (!response.ok) {
          throw new Error('Proofment admin sync failed');
        }
        return response.json();
      });
    }

    function mergeComments(changedComments) {
      var byId = {};

      state.comments.forEach(function (comment) {
        byId[String(comment.comment_id)] = comment;
      });

      (changedComments || []).forEach(function (comment) {
        byId[String(comment.comment_id)] = comment;
      });

      state.comments = Object.keys(byId).map(function (id) {
        return byId[id];
      });
    }

    function sortComments() {
      state.comments.sort(function (left, right) {
        return String(right.updated_at || '').localeCompare(String(left.updated_at || ''));
      });
    }

    function escapeHtml(value) {
      return String(value || '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
    }

    function escapeAttr(value) {
      return escapeHtml(value);
    }

    function badgeLabel(key) {
      var labels = {
        normal: 'Normal',
        high: 'High',
        general: 'General',
        content: 'Content',
        design: 'Design',
        bug: 'Bug',
        question: 'Question'
      };

      return labels[key] || key || '';
    }

    function buildPreviewUrl(pageUrl, commentId) {
      try {
        var url = new URL(pageUrl, window.location.origin);
        url.searchParams.set('proofment_website_client_feedback_admin_comment', String(commentId));
        return url.toString();
      } catch (e) {
        return pageUrl;
      }
    }

    function replyLabel(count) {
      if (!count) {
        return cfg.strings.reply;
      }

      return count + ' ' + (count === 1 ? 'Reply' : 'Replies');
    }

    function replyCountLabel(count) {
      return count + ' ' + (count === 1 ? cfg.strings.repliesSingular : cfg.strings.repliesPlural);
    }

    function nonceFieldHtml() {
      return '<input type="hidden" name="proofment_website_client_feedback_nonce" value="' + escapeAttr(cfg.actionNonce || '') + '">';
    }

    function commentCardHtml(comment) {
      var replies = Array.isArray(comment.replies) ? comment.replies : [];
      var isResolved = String(comment.status || '') === 'resolved';
      var repliesHtml = '';

      if (replies.length) {
        repliesHtml = '<div class="proofment-website-client-feedback-comment-thread">' + replies.map(function (reply) {
          return '' +
            '<div class="proofment-website-client-feedback-thread-reply">' +
              '<strong>' + escapeHtml(reply.author_name) + '</strong>' +
              '<span>' + escapeHtml(badgeLabel(reply.author_type)) + '</span>' +
              '<p>' + escapeHtml(reply.reply_text) + '</p>' +
            '</div>';
        }).join('') + '</div>';
      }

      return '' +
        '<article class="proofment-website-client-feedback-comment proofment-website-client-feedback-comment-card-compact">' +
          '<header class="proofment-website-client-feedback-comment-header">' +
            '<div class="proofment-website-client-feedback-comment-title">' +
              '<span class="proofment-website-client-feedback-comment-number">Comment #' + escapeHtml(comment.comment_id) + '</span>' +
              '<h4>' + escapeHtml(comment.author_name) + '</h4>' +
            '</div>' +
            '<div class="proofment-website-client-feedback-comment-badges">' +
              '<span class="proofment-website-client-feedback-badge">' + escapeHtml(comment.updated_at) + '</span>' +
              '<span class="proofment-website-client-feedback-badge">' + escapeHtml(replyCountLabel(replies.length)) + '</span>' +
              '<span class="proofment-website-client-feedback-badge">' + escapeHtml(badgeLabel(comment.priority)) + '</span>' +
              '<span class="proofment-website-client-feedback-badge">' + escapeHtml(badgeLabel(comment.comment_type)) + '</span>' +
            '</div>' +
          '</header>' +
          '<p class="proofment-website-client-feedback-comment-text">' + escapeHtml(comment.comment_text) + '</p>' +
          '<dl class="proofment-website-client-feedback-comment-meta proofment-website-client-feedback-comment-meta-inline">' +
            '<div><dt>Page</dt><dd><a href="' + escapeAttr(comment.page_url) + '" target="_blank" rel="noopener noreferrer">' + escapeHtml(comment.normalized_page_url) + '</a></dd></div>' +
          '</dl>' +
          '<div class="proofment-website-client-feedback-comment-toolbar">' +
            '<a class="button proofment-website-client-feedback-button-secondary" href="' + escapeAttr(buildPreviewUrl(comment.page_url, comment.comment_id)) + '" target="_blank" rel="noopener noreferrer">' + escapeHtml(cfg.strings.viewComment) + '</a>' +
            '<button type="button" class="button proofment-website-client-feedback-button-secondary" data-copy-comment-url="' + escapeAttr(comment.page_url) + '" data-copy-comment-id="' + escapeAttr(comment.comment_id) + '">Copy comment link</button>' +
            '<details class="proofment-website-client-feedback-inline-reply">' +
              '<summary class="button proofment-website-client-feedback-button-secondary">' + escapeHtml(replyLabel(replies.length)) + '</summary>' +
              '<div class="proofment-website-client-feedback-inline-reply-panel">' +
                repliesHtml +
                '<form method="post" class="proofment-website-client-feedback-reply-form">' +
                  nonceFieldHtml() +
                  '<input type="hidden" name="proofment_website_client_feedback_action" value="admin_reply">' +
                  '<input type="hidden" name="comment_id" value="' + escapeAttr(comment.comment_id) + '">' +
                  '<textarea name="reply_text" rows="3" placeholder="' + escapeAttr(cfg.strings.replyPlaceholder) + '"></textarea>' +
                  '<div class="proofment-website-client-feedback-reply-actions">' +
                    '<button class="button button-primary" type="submit">' + escapeHtml(cfg.strings.postReply) + '</button>' +
                  '</div>' +
                '</form>' +
              '</div>' +
            '</details>' +
            '<form method="post" class="proofment-website-client-feedback-inline-form">' +
              nonceFieldHtml() +
              '<input type="hidden" name="proofment_website_client_feedback_action" value="update_comment_status">' +
              '<input type="hidden" name="comment_id" value="' + escapeAttr(comment.comment_id) + '">' +
              '<input type="hidden" name="status" value="' + escapeAttr(isResolved ? 'open' : 'resolved') + '">' +
              '<button class="button proofment-website-client-feedback-button-secondary" type="submit">' + escapeHtml(isResolved ? cfg.strings.reopen : cfg.strings.resolve) + '</button>' +
            '</form>' +
          '</div>' +
        '</article>';
    }

    function renderComments() {
      var openComments = [];
      var resolvedComments = [];

      state.comments.forEach(function (comment) {
        if (String(comment.status || '') === 'resolved') {
          resolvedComments.push(comment);
          return;
        }

        openComments.push(comment);
      });

      openCount.textContent = String(state.counts.open);
      resolvedCount.textContent = String(state.counts.resolved);

      openStack.innerHTML = openComments.length
        ? openComments.map(commentCardHtml).join('')
        : '<p class="proofment-website-client-feedback-empty">' + escapeHtml(cfg.strings.noOpen) + '</p>';

      resolvedStack.innerHTML = resolvedComments.length
        ? resolvedComments.map(commentCardHtml).join('')
        : '<p class="proofment-website-client-feedback-empty">' + escapeHtml(cfg.strings.noResolved) + '</p>';
    }

    function activeInteraction() {
      var active = document.activeElement;
      return !!(active && active.closest && active.closest('.proofment-website-client-feedback-reply-form'));
    }

    function flushPending() {
      if (!state.pending || activeInteraction()) {
        return;
      }

      var fullRefresh = state.pendingFullRefresh;
      state.pending = false;
      state.pendingFullRefresh = false;
      loadComments(fullRefresh);
    }

    function loadComments(fullRefresh) {
      if (state.inFlight) {
        state.pending = true;
        state.pendingFullRefresh = state.pendingFullRefresh || !!fullRefresh;
        return;
      }

      state.inFlight = true;
      var updatedSince = fullRefresh ? '' : state.lastSync;

      requestComments(updatedSince).then(function (payload) {
        var comments = Array.isArray(payload.comments) ? payload.comments : [];

        state.counts = payload.counts;
        if (payload.partial) {
          mergeComments(comments);
        } else {
          state.comments = comments;
        }

        sortComments();

        if (payload.server_time) {
          state.lastSync = payload.server_time;
          board.setAttribute('data-last-sync', payload.server_time);
        }

        if (!payload.partial || comments.length) {
          if (activeInteraction()) {
            state.pending = true;
            state.pendingFullRefresh = true;
          } else {
            renderComments();
          }
        }
      }).catch(function () {
        state.pending = false;
        state.pendingFullRefresh = false;
      }).then(function () {
        state.inFlight = false;
        flushPending();
      });
    }

    state.pollHandle = window.setInterval(function () {
      if (document.hidden) {
        return;
      }
      loadComments(false);
    }, 15000);

    document.addEventListener('visibilitychange', function () {
      if (!document.hidden) {
        flushPending();
        loadComments(false);
      }
    });

    document.addEventListener('focusin', function () {
      flushPending();
    });

    loadComments(true);
  }

  function init() {
    initRoundForm();
    initCopyButtons();
    initAdminCommentsSync();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }

  window.addEventListener('load', initRoundForm);
})();
