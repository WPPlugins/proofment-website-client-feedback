/**
 * proofment-website-client-feedback-review-layer.js
 *
 * Client-side review toolbar, pins, comment panel, composer, replies, and page approvals.
 *
 * License: GPL-2.0-or-later
 */
(function () {
  'use strict';

  var cfg = window.ProofmentWebsiteClientFeedbackReview || {};
  if ((!cfg.reviewerSecret && !cfg.adminPreviewComment) || !cfg.restUrl) return;
  var modules = window.ProofmentWebsiteClientFeedbackReviewModules || {};
  var utils = modules.utils || {};
  var apiClient = modules.createApi ? modules.createApi(cfg, utils) : null;

  window.ProofmentWebsiteClientFeedbackReviewLayerVersion = '1.0.2';

  var state = {
    mode: 'navigate',
    commentPage: 1,
    comments: [],
    activeTab: 'open',
    panelOpen: false,
    advancedOpen: false,
    filters: { type: 'all', priority: 'all' },
    search: '',
    openThreadId: null,
    pinFrame: 0,
    selectorCache: {},
    collapsedGroups: {},
    replyModalCommentId: null,
    replyDraft: '',
    replySubmitting: false,
    lastCommentsSync: '',
    pageApproval: null,
    pageCounts: { total: 0, open: 0, resolved: 0 }
  };

  if (cfg.adminPreviewComment) {
    state.comments = [cfg.adminPreviewComment];
    assignCommentNumbers();
  }

  document.querySelectorAll('.proofment-website-client-feedback-layer').forEach(function (existingLayer) {
    existingLayer.remove();
  });

  var root = document.createElement('div');
  root.className = 'proofment-website-client-feedback-layer';
  root.innerHTML = '' +
    '<div class="proofment-website-client-feedback-review-bar" role="toolbar" aria-label="Proofment review toolbar">' +
      '<div class="proofment-website-client-feedback-review-copy"><strong>Website Review</strong><span>Browse around the site normally.</span></div>' +
      '<div class="proofment-website-client-feedback-review-actions">' +
        '<button class="proofment-website-client-feedback-primary" data-action="feedback">Leave feedback</button>' +
        '<button data-action="comments">Comments <span data-comment-count>0</span></button>' +
        '<button data-action="round-summary">Round summary</button><button data-action="approve">Approve page</button>' +
        '<button data-action="exit">Exit</button>' +
      '</div>' +
    '</div>' +
    '<div class="proofment-website-client-feedback-cursor-label" hidden><span class="proofment-website-client-feedback-cursor-icon" aria-hidden="true"></span><strong>Click to comment</strong></div>' +
    '<div class="proofment-website-client-feedback-pins" aria-hidden="false"></div>' +
    '<aside class="proofment-website-client-feedback-panel" aria-label="Proofment comments" hidden></aside>';
  var bar = root.querySelector('.proofment-website-client-feedback-review-bar');
  var pinsRoot = root.querySelector('.proofment-website-client-feedback-pins');
  var panel = root.querySelector('.proofment-website-client-feedback-panel');
  var cursorLabel = root.querySelector('.proofment-website-client-feedback-cursor-label');
  var commentCount = root.querySelector('[data-comment-count]');
  var actions = root.querySelector('.proofment-website-client-feedback-review-actions');
  var lastFocus = null;
  var syncManager = null;
  var targetManager = null;

  if (!bar || !pinsRoot || !panel || !cursorLabel || !actions) return;

  if (cfg.adminPreviewComment) {
    var previewStrong = bar.querySelector('.proofment-website-client-feedback-review-copy strong');
    var previewSpan = bar.querySelector('.proofment-website-client-feedback-review-copy span');
    if (previewStrong) previewStrong.textContent = 'Admin comment preview';
    if (previewSpan) previewSpan.textContent = 'Review the saved comment location on this page.';
    actions.innerHTML = '<button data-action="comments">Comments <span data-comment-count>0</span></button><button data-action="exit">Exit</button>';
  } else {
    applyIdentityCopy();
  }

  document.body.appendChild(root);
  document.documentElement.classList.add('proofment-website-client-feedback-review-active');
  updateAdminOffset();
  applyCriticalLayoutStyles();

  syncManager = modules.createSyncManager ? modules.createSyncManager({
    state: state,
    getComments: getComments,
    assignCommentNumbers: assignCommentNumbers,
    derivePageCounts: derivePageCountsFromComments,
    renderState: function (loadOptions) {
      updateCount();
      renderPins();
      if (state.panelOpen && ((loadOptions && loadOptions.forcePanel) || !state.replyModalCommentId)) {
        renderPanel();
      }
    }
  }) : null;

  targetManager = modules.createTargetManager ? modules.createTargetManager({
    state: state,
    root: root,
    pinsRoot: pinsRoot,
    resolveSelector: resolveSelector,
    clampViewport: clampViewport,
    controlsReserveHeight: controlsReserveHeight
  }) : null;

  function freshUrl(path) {
    if (utils.freshUrl) {
      return utils.freshUrl(cfg.restUrl, path);
    }
    var separator = path.indexOf('?') === -1 ? '?' : '&';
    return cfg.restUrl + path + separator + '_proofment_website_client_feedback_ts=' + String(Date.now());
  }

  function api(path, method, payload) {
    if (apiClient && apiClient.request) {
      return apiClient.request(path, method, payload);
    }
    if (!cfg.reviewerSecret) {
      return Promise.reject(new Error('Proofment request failed'));
    }
    payload = payload || {};
    payload.reviewer_secret = cfg.reviewerSecret;
    payload.current_url = window.location.href;
    return window.fetch(freshUrl(path), {
      method: method || 'POST',
      cache: 'no-store',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    }).then(function (res) {
      if (res.ok) return res.json();
      return res.json().catch(function () { return {}; }).then(function (body) {
        var message = body && body.message ? String(body.message) : 'Proofment request failed';
        throw new Error(message);
      });
    });
  }

  function getComments(updatedSince) {
    if (!cfg.reviewerSecret) {
      return Promise.resolve(state.comments);
    }
    if (apiClient && apiClient.comments) {
      return apiClient.comments('', state.commentPage);
    }
    var url = freshUrl('comments?current_url=' + encodeURIComponent(window.location.href));
    return window.fetch(url, { headers: { 'X-Proofment-Reviewer': cfg.reviewerSecret }, credentials: 'same-origin', cache: 'no-store' }).then(function (res) {
      if (!res.ok) throw new Error('Proofment request failed');
      return res.json();
    });
  }

  function loadComments(options) {
    options = options || {};
    if (cfg.adminPreviewComment && !cfg.reviewerSecret) {
      updateCount();
      renderPins();
      if (state.panelOpen || options.forcePanel) {
        renderPanel();
      }
      return Promise.resolve();
    }
    if (syncManager && syncManager.loadComments) {
      return syncManager.loadComments(options);
    }
    return Promise.resolve();
  }

  function startLiveUpdates() {
    if (syncManager && syncManager.start) {
      syncManager.start();
    }
  }

  function stopLiveUpdates() {
    if (syncManager && syncManager.stop) {
      syncManager.stop();
    }
  }

  function updateCount() {
    var open = openCommentCount();
    commentCount = root.querySelector('[data-comment-count]');
    if (commentCount) commentCount.textContent = String(open);
    syncApproveActionState();
  }

  function derivePageCountsFromComments(comments) {
    comments = Array.isArray(comments) ? comments : [];
    var resolved = comments.filter(function (comment) {
      return comment.status === 'resolved';
    }).length;

    return {
      total: comments.length,
      open: comments.length - resolved,
      resolved: resolved
    };
  }

  function openCommentCount() {
    return Number(state.pageCounts.open || 0);
  }

  function syncApproveActionState() {
    var approveButton = root.querySelector('[data-action="approve"]');
    if (!approveButton) return;
    approveButton.hidden = !cfg.settings || !cfg.settings.allow_client_page_approval;
    var blocked = openCommentCount() > 0;
    var labels = { approved: 'Approved', approved_with_changes: 'Approved with changes', needs_work: 'Needs work' };
    approveButton.textContent = labels[(state.pageApproval || {}).status] || (blocked ? 'Review decision' : 'Approve page');
  }

  function showHelper() {
    if (cfg.adminPreviewComment) return;
    var key = 'proofment_website_client_feedback_seen_helper_' + String(cfg.reviewerSessionId || cfg.activeSessionId || 'session');
    try {
      if (window.sessionStorage.getItem(key)) return;
      window.sessionStorage.setItem(key, '1');
    } catch (e) {}

    var helper = document.createElement('div');
    helper.className = 'proofment-website-client-feedback-helper';
    helper.innerHTML = '' +
      '<h2>You are in review mode.</h2>' +
      '<p>Move around the site like normal. When you want to leave feedback, click Leave feedback, then click anywhere on the page.</p>' +
      '<div><button data-helper-close>Got it</button><button class="proofment-website-client-feedback-primary" data-helper-feedback>Leave feedback</button></div>';
    root.appendChild(helper);
    applyHelperCriticalStyles(helper);
    helper.querySelector('[data-helper-close]').addEventListener('click', function () { helper.remove(); });
    helper.querySelector('[data-helper-feedback]').addEventListener('click', function () {
      helper.remove();
      startCommentMode();
    });
  }

  function startCommentMode() {
    if (cfg.adminPreviewComment) return;
    if (!bar || !actions || !cursorLabel) return;
    closePanel();
    restoreCommentMode();
  }

  function restoreCommentMode() {
    if (cfg.adminPreviewComment) return;
    if (!bar || !actions || !cursorLabel) return;
    state.mode = 'comment';
    bar.classList.add('is-commenting');
    var copyStrong = bar.querySelector('.proofment-website-client-feedback-review-copy strong');
    var copySpan = bar.querySelector('.proofment-website-client-feedback-review-copy span');
    if (copyStrong) copyStrong.textContent = 'Comment mode';
    if (copySpan) copySpan.innerHTML = 'Click anywhere to leave feedback.<br>' + identityLabel();
    actions.innerHTML = '<button data-action="cancel-comment">Cancel</button>';
    document.documentElement.classList.add('proofment-website-client-feedback-comment-mode');
    hideCursorLabel();
  }

  function cancelCommentMode() {
    if (!bar || !actions || !cursorLabel) return;
    state.mode = 'navigate';
    bar.classList.remove('is-commenting');
    var copyStrong = bar.querySelector('.proofment-website-client-feedback-review-copy strong');
    var copySpan = bar.querySelector('.proofment-website-client-feedback-review-copy span');
    if (copyStrong) copyStrong.textContent = 'Website Review';
    if (copySpan) copySpan.innerHTML = 'Browse around the site normally.<br>' + identityLabel();
    actions.innerHTML = '<button class="proofment-website-client-feedback-primary" data-action="feedback">Leave feedback</button><button data-action="comments">Comments <span data-comment-count>0</span></button><button data-action="round-summary">Round summary</button><button data-action="approve">Approve page</button><button data-action="exit">Exit</button>';
    updateCount();
    document.documentElement.classList.remove('proofment-website-client-feedback-comment-mode');
    hideCursorLabel();
    closeComposer();
  }

  function renderPins() {
    if (!pinsRoot) return;
    pinsRoot.innerHTML = '';
    var groups = {};
    state.comments.forEach(function (comment) {
      var x = Math.round(parseFloat(comment.x_percent || 0) / 4) * 4;
      var y = Math.round(parseFloat(comment.y_percent || 0) / 4) * 4;
      var key = x + ':' + y;
      groups[key] = groups[key] || [];
      groups[key].push(comment);
    });
    Object.keys(groups).forEach(function (key) {
      var group = groups[key].slice().sort(function (a, b) {
        return commentNumber(a) - commentNumber(b);
      });
      var unresolved = group.filter(function (item) { return item.status !== 'resolved'; });
      var comment = unresolved[0] || group[0];
      var groupResolved = group.every(function (item) { return item.status === 'resolved'; });
      var pin = document.createElement('button');
      pin.className = 'proofment-website-client-feedback-pin';
      if (group.length > 1) pin.classList.add('has-group');
      if (groupResolved) pin.classList.add('is-resolved');
      pin.style.setProperty('--proofment-website-client-feedback-pin-color', reviewerColor(comment));
      pin.setAttribute('data-x-percent', String(comment.x_percent || 0));
      pin.setAttribute('data-y-percent', String(comment.y_percent || 0));
      pin.setAttribute('data-page-x', String(comment.page_x || ''));
      pin.setAttribute('data-page-y', String(comment.page_y || ''));
      pin.setAttribute('data-selector', String(comment.dom_selector || ''));
      pin.setAttribute('data-element-x-percent', String(comment.element_x_percent || ''));
      pin.setAttribute('data-element-y-percent', String(comment.element_y_percent || ''));
      pin.setAttribute('data-comment-ids', group.map(function (item) { return String(item.comment_id); }).join(','));
      pin.innerHTML = '<span class="proofment-website-client-feedback-pin-number">' + escapeHtml(String(commentNumber(comment))) + '</span><span class="proofment-website-client-feedback-pin-status" aria-hidden="true">' + (groupResolved ? '&#10003;' : '') + '</span>' + (group.length > 1 ? '<span class="proofment-website-client-feedback-pin-group-count">+' + escapeHtml(String(group.length - 1)) + '</span>' : '');
      pin.setAttribute('aria-label', group.length > 1 ? 'Comment ' + commentNumber(comment) + ' and ' + (group.length - 1) + ' more comments' : 'Comment ' + commentNumber(comment));
      pin.addEventListener('click', function (event) {
        event.preventDefault();
        state.openThreadId = comment.comment_id;
        openPanel(group);
      });
      pinsRoot.appendChild(pin);
    });
    schedulePositionPins();
  }

  function schedulePositionPins(debugContext) {
    if (targetManager && targetManager.schedulePositionPins) {
      targetManager.schedulePositionPins(debugContext);
      return;
    }
    if (state.pinFrame) return;
  }

  function resolveSelector(selector) {
    if (!selector || selector.length > 255) return null;
    if (Object.prototype.hasOwnProperty.call(state.selectorCache, selector)) {
      return state.selectorCache[selector];
    }
    try {
      var element = document.querySelector(selector);
      if (!element || element.closest('.proofment-website-client-feedback-layer')) {
        state.selectorCache[selector] = null;
        return null;
      }
      state.selectorCache[selector] = element;
      return element;
    } catch (e) {
      state.selectorCache[selector] = null;
      return null;
    }
  }

  function clampViewport(value, min, max) {
    if (utils.clampViewport) {
      return utils.clampViewport(value, min, max);
    }
    if (!isFinite(value)) return min;
    return Math.max(min, Math.min(max, value));
  }

  function openPanel(forcedList) {
    if (!panel) return;
    if (state.mode === 'comment') {
      cancelCommentMode();
    }
    state.panelOpen = true;
    panel.hidden = false;
    panel.classList.add('is-open');
    hideCursorLabel();
    renderPanel(forcedList);
  }

  function closePanel() {
    if (!panel) return;
    state.panelOpen = false;
    state.replyModalCommentId = null;
    state.replyDraft = '';
    state.replySubmitting = false;
    panel.hidden = true;
    panel.classList.remove('is-open');
    hideCursorLabel();
  }

  function filteredComments() {
    return state.comments.filter(function (comment) {
      var text = [comment.comment_text, comment.author_name, cleanSection(comment)].join(' ').toLowerCase();
      if (state.search && text.indexOf(state.search.toLowerCase()) === -1) return false;
      if (state.activeTab !== 'resolved' && comment.status === 'resolved') return false;
      if (state.activeTab === 'resolved' && comment.status !== 'resolved') return false;
      if (state.filters.type !== 'all' && comment.comment_type !== state.filters.type) return false;
      if (state.filters.priority !== 'all' && comment.priority !== state.filters.priority) return false;
      return true;
    });
  }

  function renderPanel(forcedList) {
    if (!panel) return;
    var search = panel.querySelector('input[type="search"]');
    var restoreSearch = search && search === document.activeElement;
    var caret = restoreSearch ? search.selectionStart : 0;
    var comments = forcedList || filteredComments();
    var openCount = openCommentCount();
    var summary = panelSummary();
    panel.innerHTML = '' +
      '<header><div><h2>Comments</h2><p>' + openCount + ' open ' + (openCount === 1 ? 'item' : 'items') + '</p></div><button type="button" data-close aria-label="Close comments">Close</button></header>' +
      '<div class="proofment-website-client-feedback-panel-summary">' +
        summaryButton('all', 'Open', summary.total) +
        summaryButton('priority:normal', 'Normal', summary.normal) +
        summaryButton('priority:high', 'High', summary.high) +
        summaryButton('resolved', 'Resolved', summary.resolved) +
      '</div>' +
      '<div class="proofment-website-client-feedback-search-row"><label class="proofment-website-client-feedback-search"><span>Search</span><input type="search" value="' + escapeAttr(state.search) + '" placeholder="Find feedback"></label><label class="proofment-website-client-feedback-inline-select"><span>Type</span><select data-filter-type><option value="all">All types</option><option value="general">General</option><option value="content">Content</option><option value="design">Design</option><option value="bug">Bug</option><option value="question">Question</option></select></label></div>' +
      '<div class="proofment-website-client-feedback-comment-list"></div>';

    if (restoreSearch) {
      search = panel.querySelector('input[type="search"]');
      search.focus();
      search.setSelectionRange(caret, caret);
    }
    var pages = Math.ceil(state.pageCounts.total / 50);
    if (pages > 1) {
      var nav = document.createElement('nav');
      nav.innerHTML = '<button data-page-step="-1">Previous</button> Page ' + state.commentPage + ' of ' + pages + ' <button data-page-step="1">Next</button>';
      nav.firstElementChild.disabled = state.commentPage <= 1;
      nav.lastElementChild.disabled = state.commentPage >= pages;
      panel.appendChild(nav);
    }
    var typeSelect = panel.querySelector('[data-filter-type]');
    if (typeSelect) typeSelect.value = state.filters.type;

    var list = panel.querySelector('.proofment-website-client-feedback-comment-list');
    if (!comments.length) {
      list.innerHTML = '<div class="proofment-website-client-feedback-empty"><strong>No comments on this page yet.</strong><p>Click Leave feedback, then click anywhere on the page.</p><button class="proofment-website-client-feedback-primary" data-empty-feedback>Leave feedback</button></div>';
      return;
    }

    comments.slice().sort(function (a, b) {
      return compareCommentDatesDesc(a, b);
    }).forEach(function (comment) {
      list.appendChild(commentCard(comment));
    });
  }

  function summaryButton(filter, labelText, count) {
    return '<button type="button" class="proofment-website-client-feedback-summary-pill' + (summaryIsActive(filter) ? ' is-active' : '') + '" data-summary-filter="' + escapeAttr(filter) + '"><strong>' + count + '</strong>' + escapeHtml(labelText) + '</button>';
  }

  function summaryIsActive(filter) {
    if (filter === 'all') return state.activeTab !== 'resolved' && state.filters.priority === 'all';
    if (filter === 'priority:normal') return state.filters.priority === 'normal';
    if (filter === 'resolved') return state.activeTab === 'resolved';
    if (filter === 'priority:high') return state.filters.priority === 'high';
    return false;
  }

  function panelSummary() {
    return {
      total: state.pageCounts.open,
      open: state.pageCounts.open,
      normal: state.pageCounts.normal || 0,
      high: state.pageCounts.high || 0,
      resolved: state.pageCounts.resolved
    };
  }

  function cleanSection(comment) {
    var raw = comment.nearest_heading_text || inferSection(comment.y_percent);
    raw = String(raw || 'Section near article card').replace(/([a-z])([A-Z])/g, '$1 $2').replace(/\s+/g, ' ').trim();
    if (!raw || raw.length < 3) raw = 'Section near article card';
    if (raw === raw.toUpperCase() && raw.length > 12) raw = raw.charAt(0) + raw.slice(1).toLowerCase();
    return raw.length > 48 ? raw.slice(0, 45).trim() + '...' : raw;
  }

  function inferSection(y) {
    y = parseFloat(y || 0);
    if (y < 12) return 'Header';
    if (y < 30) return 'Hero';
    if (y > 86) return 'Footer';
    return 'Main content';
  }

  function identityLabel() {
    if (!cfg.reviewerName) return '';
    return 'Commenting as ' + escapeHtml(cfg.reviewerName) + (cfg.identityType === 'wp_user' ? ' (team)' : '') + '.';
  }

  function applyIdentityCopy() {
    if (!bar) return;
    var copyStrong = bar.querySelector('.proofment-website-client-feedback-review-copy strong');
    var copySpan = bar.querySelector('.proofment-website-client-feedback-review-copy span');
    if (copyStrong) copyStrong.textContent = 'Website Review';
    if (copySpan) copySpan.innerHTML = 'Browse around the site normally.<br>' + identityLabel();
  }

  function commentCard(comment) {
    var createdAt = formatCommentDate(comment && comment.created_at ? comment.created_at : '');
    var replyCount = parseInt(comment.reply_count || 0, 10) || 0;
    var card = document.createElement('article');
    card.className = 'proofment-website-client-feedback-comment-card';
    card.style.setProperty('--proofment-website-client-feedback-accent', reviewerColor(comment));
    card.setAttribute('data-comment-id', String(comment.comment_id));
    card.setAttribute('data-status', String(comment.status || 'open'));
    if (String(state.openThreadId) === String(comment.comment_id)) card.classList.add('is-open');
    card.innerHTML = '' +
      '<div class="proofment-website-client-feedback-comment-top"><div class="proofment-website-client-feedback-comment-marker">Comment ' + escapeHtml(String(commentNumber(comment))) + '</div><div class="proofment-website-client-feedback-comment-thread-meta"><span>' + escapeHtml(createdAt) + '</span><span>' + replyCount + ' ' + (replyCount === 1 ? 'reply' : 'replies') + '</span></div></div>' +
      '<div class="proofment-website-client-feedback-comment-main"><div class="proofment-website-client-feedback-comment-main-meta"><strong class="proofment-website-client-feedback-comment-author">' + escapeHtml(comment.author_name || '') + '</strong></div><p class="proofment-website-client-feedback-comment-body">' + escapeHtml(comment.comment_text || '') + '</p></div>' +
      '<div class="proofment-website-client-feedback-replies">' + (comment.replies || []).map(function (reply) { return '<div class="proofment-website-client-feedback-reply-item"><div class="proofment-website-client-feedback-reply-top"><strong class="proofment-website-client-feedback-reply-author">' + escapeHtml(reply.author_name || '') + '</strong><span class="proofment-website-client-feedback-reply-date">' + escapeHtml(formatCommentDate(reply && reply.created_at ? reply.created_at : '')) + '</span></div><p class="proofment-website-client-feedback-reply-text">' + escapeHtml(reply.reply_text || '') + '</p></div>'; }).join('') + '</div>' +
      '<div class="proofment-website-client-feedback-card-actions"><button type="button" class="proofment-website-client-feedback-action-button" data-jump>Jump to spot</button><button type="button" class="proofment-website-client-feedback-action-button" data-copy-comment title="Copy comment link">&#128279; Copy link</button>' + (cfg.adminPreviewComment ? '' : '<button type="button" class="proofment-website-client-feedback-action-button" data-reply>Reply</button>' + resolveButton(comment)) + '</div>';
    return card;
  }

  function resolveButton(comment) {
    if (!canResolveComment(comment)) return '';
    return '<button type="button" class="proofment-website-client-feedback-action-button" data-mark-done>' + escapeHtml(comment.status === 'resolved' ? 'Reopen' : 'Resolve') + '</button>';
  }

  function canResolveComment(comment) {
    if (!cfg.settings || !cfg.settings.allow_client_resolve_own) return false;

    return String(comment && comment.reviewer_session_id ? comment.reviewer_session_id : '') === String(cfg.reviewerSessionId || '');
  }

  function markDone(comment) {
    if (cfg.adminPreviewComment) return;
    if (!canResolveComment(comment)) return;
    api('comments/' + comment.comment_id + '/resolve', 'POST', { status: comment.status === 'resolved' ? 'open' : 'resolved' }).then(function () {
      state.openThreadId = comment.comment_id;
      loadComments({ forcePanel: true, fullRefresh: true });
    }).catch(function () {});
  }

  function openReply(card, comment) {
    if (cfg.adminPreviewComment) return;
    closeReplyModal();
    state.replyModalCommentId = comment.comment_id;
    state.replySubmitting = false;
    state.replyDraft = state.replyDraft || '';
    appendReplyModal(comment);
  }

  function appendReplyModal(comment) {
    var modal = document.createElement('form');
    modal.className = 'proofment-website-client-feedback-reply-modal';
    modal.innerHTML = '<div class="proofment-website-client-feedback-reply-modal-card"><header><h3>Reply</h3></header><p>Replying to ' + escapeHtml(comment.author_name || 'comment') + '</p><textarea required placeholder="Write a reply..."></textarea><div class="proofment-website-client-feedback-reply-error" role="alert"></div><footer><button type="button" data-cancel-reply>Cancel</button><button class="proofment-website-client-feedback-primary" type="submit">Reply</button></footer></div>';
    root.appendChild(modal);
    var textarea = modal.querySelector('textarea');
    var cancelButtons = modal.querySelectorAll('[data-cancel-reply]');
    var submitButton = modal.querySelector('button[type="submit"]');
    if (textarea) {
      textarea.value = state.replyDraft || '';
      textarea.focus();
      textarea.setSelectionRange(textarea.value.length, textarea.value.length);
      textarea.addEventListener('input', function () {
        state.replyDraft = textarea.value;
      });
    }
    cancelButtons.forEach(function (cancelButton) {
      cancelButton.addEventListener('click', function (event) {
        event.preventDefault();
        event.stopPropagation();
        closeReplyModal(true);
      });
    });
    if (submitButton) {
      submitButton.addEventListener('click', function (event) {
        event.stopPropagation();
      });
    }
    modal.addEventListener('submit', function (event) {
      event.preventDefault();
      event.stopPropagation();
      if (state.replySubmitting) return;
      var text = modal.querySelector('textarea').value.trim();
      var error = modal.querySelector('.proofment-website-client-feedback-reply-error');
      if (error) error.textContent = '';
      if (!text) return;
      state.replyDraft = text;
      state.replySubmitting = true;
      modal.classList.add('is-submitting');
      if (submitButton) submitButton.disabled = true;
      api('comments/' + comment.comment_id + '/replies', 'POST', { reply_text: text }).then(function () {
        appendReplyToState(comment.comment_id, text);
        state.openThreadId = comment.comment_id;
        closeReplyModal();
        renderPins();
        renderPanel();
        loadComments({ forcePanel: true, fullRefresh: true });
      }).catch(function (err) {
        state.replySubmitting = false;
        modal.classList.remove('is-submitting');
        if (submitButton) submitButton.disabled = false;
        if (error) error.textContent = err && err.message ? err.message : 'Unable to save reply right now.';
      });
    });
  }

  function closeReplyModal(clearDraft) {
    var old = root.querySelector('.proofment-website-client-feedback-reply-modal');
    if (old) old.remove();
    state.replyModalCommentId = null;
    state.replySubmitting = false;
    if (clearDraft !== false) state.replyDraft = '';
  }

  function appendReplyToState(commentId, text) {
    var comment = null;
    for (var i = 0; i < state.comments.length; i += 1) {
      if (String(state.comments[i].comment_id) === String(commentId)) {
        comment = state.comments[i];
        break;
      }
    }
    if (!comment) return;
    comment.replies = Array.isArray(comment.replies) ? comment.replies : [];
    comment.replies.push({
      author_name: cfg.reviewerName || 'You',
      author_type: 'client',
      reply_text: text
    });
    comment.reply_count = (parseInt(comment.reply_count || 0, 10) || 0) + 1;
  }

  function jumpToComment(comment) {
    if (targetManager && targetManager.jumpToComment) {
      targetManager.jumpToComment(comment);
    }
  }

  function openComposer(event) {
    if (cfg.adminPreviewComment) return;
    if (state.mode !== 'comment') return;
    if (event.target.closest('.proofment-website-client-feedback-layer')) return;
    event.preventDefault();
    event.stopPropagation();
    var documentWidth = Math.max(document.documentElement.scrollWidth, document.body.scrollWidth, window.innerWidth);
    var documentHeight = Math.max(document.documentElement.scrollHeight, document.body.scrollHeight, window.innerHeight);
    var pageX = window.scrollX + event.clientX;
    var pageY = window.scrollY + event.clientY;
    window.ProofmentWebsiteClientFeedbackPendingClick = {
      clientX: event.clientX,
      clientY: event.clientY,
      pageX: pageX,
      pageY: pageY,
      scrollX: window.scrollX,
      scrollY: window.scrollY,
      documentWidth: documentWidth,
      documentHeight: documentHeight
    };
    showComposer(
      (pageX / Math.max(1, documentWidth)) * 100,
      (pageY / Math.max(1, documentHeight)) * 100,
      event.target,
      event.clientX,
      event.clientY
    );
  }

  function showComposer(x, y, target, clientX, clientY) {
    closeComposer();
    lastFocus = document.activeElement;
    hideCursorLabel();
    var composer = document.createElement('form');
    composer.className = 'proofment-website-client-feedback-composer';
    composer.innerHTML = '' +
      '<header class="proofment-website-client-feedback-composer-header"><h2>Leave feedback</h2><fieldset class="proofment-website-client-feedback-priority" aria-label="Priority"><label><input type="radio" name="priority" value="normal" checked><span>Normal</span></label><label><input type="radio" name="priority" value="high"><span>High</span></label></fieldset></header>' +
      '<textarea required placeholder="What should change here?"></textarea>' +
      '<label class="proofment-website-client-feedback-type-select"><span>Feedback type</span><select name="type"><option value="general">General</option><option value="content">Content</option><option value="design">Design</option><option value="bug">Bug</option><option value="question">Question</option></select></label>' +
      '<footer><button type="button" data-cancel>Cancel</button><button class="proofment-website-client-feedback-primary" type="submit">Add comment</button></footer>';
    root.appendChild(composer);
    positionComposer(composer, clientX, clientY);
    composer.querySelector('textarea').focus();
    composer.querySelector('[data-cancel]').addEventListener('click', function () {
      closeComposer();
      cancelCommentMode();
    });
    composer.addEventListener('submit', function (event) {
      event.preventDefault();
      event.stopPropagation();
      var text = composer.querySelector('textarea').value.trim();
      if (!text) return;
      var rect = target && target.getBoundingClientRect ? target.getBoundingClientRect() : null;
      var elementXPercent = rect && rect.width > 0 ? (window.ProofmentWebsiteClientFeedbackPendingClick.clientX - rect.left) / rect.width : 0;
      var elementYPercent = rect && rect.height > 0 ? (window.ProofmentWebsiteClientFeedbackPendingClick.clientY - rect.top) / rect.height : 0;
      var payload = {
        page_url: window.location.href,
        comment_text: text,
        comment_type: composer.elements.type.value || 'general',
        priority: composer.elements.priority.value || 'normal',
        x_percent: x,
        y_percent: y,
        client_x: window.ProofmentWebsiteClientFeedbackPendingClick.clientX,
        client_y: window.ProofmentWebsiteClientFeedbackPendingClick.clientY,
        page_x: window.ProofmentWebsiteClientFeedbackPendingClick.pageX,
        page_y: window.ProofmentWebsiteClientFeedbackPendingClick.pageY,
        scroll_x: window.ProofmentWebsiteClientFeedbackPendingClick.scrollX,
        viewport_width: window.innerWidth,
        viewport_height: window.innerHeight,
        document_width: window.ProofmentWebsiteClientFeedbackPendingClick.documentWidth,
        document_height: window.ProofmentWebsiteClientFeedbackPendingClick.documentHeight,
        scroll_y: window.ProofmentWebsiteClientFeedbackPendingClick.scrollY,
        device_type: window.innerWidth < 720 ? 'mobile' : 'desktop',
        browser_name: navigator.userAgentData ? 'Chromium-based' : 'Browser',
        browser_version: '',
        operating_system: navigator.platform || '',
        dom_selector: selectorFor(target),
        element_label: elementLabel(target),
        nearest_heading_text: nearestHeading(target),
        element_rect: rect ? { left: rect.left, top: rect.top, width: rect.width, height: rect.height } : { left: 0, top: 0, width: 0, height: 0 },
        element_x_percent: Math.max(0, Math.min(1, elementXPercent)),
        element_y_percent: Math.max(0, Math.min(1, elementYPercent))
      };
      api('comments', 'POST', {
        page_url: payload.page_url,
        comment_text: payload.comment_text,
        comment_type: payload.comment_type,
        priority: payload.priority,
        x_percent: payload.x_percent,
        y_percent: payload.y_percent,
        client_x: payload.client_x,
        client_y: payload.client_y,
        page_x: payload.page_x,
        page_y: payload.page_y,
        scroll_x: payload.scroll_x,
        viewport_width: payload.viewport_width,
        viewport_height: payload.viewport_height,
        document_width: payload.document_width,
        document_height: payload.document_height,
        scroll_y: payload.scroll_y,
        device_type: payload.device_type,
        browser_name: payload.browser_name,
        browser_version: payload.browser_version,
        operating_system: payload.operating_system,
        dom_selector: payload.dom_selector,
        element_label: payload.element_label,
        nearest_heading_text: payload.nearest_heading_text,
        element_rect: payload.element_rect,
        element_x_percent: payload.element_x_percent,
        element_y_percent: payload.element_y_percent
      }).then(function (comment) {
        state.openThreadId = comment.comment_id;
        closeComposer();
        return loadComments({ fullRefresh: true }).catch(function () {}).then(function () {
          restoreCommentMode();
          window.setTimeout(function () { schedulePositionPins(payload); }, 120);
        });
      }).catch(function (error) {
        var message = composer.querySelector('[role="alert"]') || document.createElement('p');
        message.setAttribute('role', 'alert');
        message.textContent = error.message || 'Unable to save feedback. Please retry.';
        composer.appendChild(message);
      });
    });
  }

  function positionComposer(composer, clientX, clientY) {
    if (!composer) return;

    var viewportWidth = Math.max(document.documentElement.clientWidth, window.innerWidth || 0);
    var viewportHeight = Math.max(document.documentElement.clientHeight, window.innerHeight || 0);
    var margin = 16;

    if (viewportWidth <= 720) {
      var mobileReserve = controlsReserveHeight();
      composer.style.left = '12px';
      composer.style.right = '12px';
      composer.style.width = 'auto';
      composer.style.top = 'auto';
      composer.style.bottom = Math.max(12, mobileReserve + 12) + 'px';
      return;
    }

    var rect = composer.getBoundingClientRect();
    var width = Math.min(rect.width || 380, viewportWidth - margin * 2);
    var height = Math.min(rect.height || 320, viewportHeight - margin * 2);
    var reserve = controlsReserveHeight();
    var maxBottom = Math.max(margin, viewportHeight - reserve - margin);
    var left = clientX + 18;
    var top = clientY + 18;

    if (left + width > viewportWidth - margin) {
      left = clientX - width - 18;
    }

    if (top + height > maxBottom) {
      top = clientY - height - 18;
    }

    left = Math.max(margin, Math.min(left, viewportWidth - width - margin));
    top = Math.max(margin, Math.min(top, maxBottom - height));

    composer.style.left = Math.round(left) + 'px';
    composer.style.top = Math.round(top) + 'px';
    composer.style.right = 'auto';
    composer.style.bottom = 'auto';
  }

  function controlsReserveHeight() {
    var reserve = 0;
    [bar].forEach(function (element) {
      if (!element || element.hidden) return;
      var rect = element.getBoundingClientRect();
      if (!rect.height || (cfg.settings && cfg.settings.toolbar_position === 'top')) return;
      reserve = Math.max(reserve, Math.max(0, window.innerHeight - rect.top));
    });
    return reserve;
  }

  function closeComposer() {
    var old = root.querySelector('.proofment-website-client-feedback-composer');
    if (old) old.remove();
    hideCursorLabel();
    if (lastFocus && lastFocus.focus) lastFocus.focus();
  }

  function openApproval() {
    if (cfg.adminPreviewComment) return;
    if (!cfg.settings.allow_client_page_approval) return;
    cancelCommentMode();
    closeComposer();
    hideCursorLabel();
    var modal = document.createElement('form');
    modal.className = 'proofment-website-client-feedback-approval';
    modal.innerHTML = '' +
      '<h2>Approve page</h2>' +
      '<label><input type="radio" name="status" value="approved" checked> Approve as-is</label>' +
      '<label><input type="radio" name="status" value="approved_with_changes"> Approve after listed changes</label>' +
      '<label><input type="radio" name="status" value="needs_work"> Needs more work</label>' +
      '<textarea name="note" placeholder="Optional note"></textarea>' +
      '<footer><button type="button" data-cancel>Cancel</button><button class="proofment-website-client-feedback-primary" type="submit">Mark as done</button></footer>';
    root.appendChild(modal);
    if (openCommentCount() > 0) {
      modal.querySelectorAll('input[name="status"]').forEach(function (input) {
        input.disabled = input.value !== 'needs_work';
        input.checked = !input.disabled;
      });
    }
    modal.querySelector('[data-cancel]').addEventListener('click', function () { modal.remove(); });
    modal.addEventListener('submit', function (event) {
      event.preventDefault();
      api('approvals', 'POST', { page_url: window.location.href, status: modal.elements.status.value, note: modal.elements.note.value }).then(function (response) {
        state.pageApproval = response || null;
        syncApproveActionState();
        modal.remove();
      }).catch(function (error) {
        var message = modal.querySelector('[role="alert"]') || document.createElement('p');
        message.setAttribute('role', 'alert');
        message.textContent = error.message || 'Unable to save approval. Please retry.';
        modal.appendChild(message);
      });
    });
  }

  function exitReview() {
    if (cfg.adminPreviewComment) {
      hideCursorLabel();
      root.remove();
      document.documentElement.classList.remove('proofment-website-client-feedback-comment-mode');
      document.documentElement.classList.remove('proofment-website-client-feedback-review-active');
      try {
        var adminUrl = new URL(window.location.href);
        adminUrl.searchParams.delete('proofment_website_client_feedback_admin_comment');
        window.history.replaceState({}, document.title, adminUrl.toString());
      } catch (e) {}
      return;
    }
    api('review/exit', 'POST', {}).catch(function () {}).then(function () {
      stopLiveUpdates();
      if (cfg.clearStorage) cfg.clearStorage();
      hideCursorLabel();
      root.remove();
      document.documentElement.classList.remove('proofment-website-client-feedback-comment-mode');
      document.documentElement.classList.remove('proofment-website-client-feedback-review-active');
    });
  }

  bar.addEventListener('click', function (event) {
    var button = event.target.closest('[data-action]');
    if (!button) return;
    if (button.disabled) return;
    var helper = root.querySelector('.proofment-website-client-feedback-helper');
    if (helper) helper.remove();
    var action = button.getAttribute('data-action');
    if (action !== 'round-summary') closeRoundSummary();
    if (action === 'feedback') startCommentMode();
    if (action === 'comments') openPanel();
    if (action === 'cancel-comment') cancelCommentMode();
    if (action === 'round-summary') openRoundSummary();
    if (action === 'approve') openApproval();
    if (action === 'exit') exitReview();
  });

  root.addEventListener('click', function (event) {
    if (event.target.closest('[data-action="cancel-comment"]')) cancelCommentMode();
  });

  panel.addEventListener('input', function (event) {
    if (event.target.matches('input[type="search"]')) {
      state.search = event.target.value;
      renderPanel();
    }
  });

  panel.addEventListener('change', function (event) {
    if (event.target.matches('[data-filter-type]')) state.filters.type = event.target.value;
    renderPanel();
    renderPins();
  });

  panel.addEventListener('click', function (event) {
    var step = event.target.closest('[data-page-step]');
    if (step) {
      state.commentPage += Number(step.dataset.pageStep);
      loadComments({ fullRefresh: true, forcePanel: true });
      return;
    }
    var close = event.target.closest('[data-close]');
    var sectionToggle = event.target.closest('[data-section-toggle]');
    var summaryFilter = event.target.closest('[data-summary-filter]');
    var emptyFeedback = event.target.closest('[data-empty-feedback]');
    var jumpButton = event.target.closest('[data-jump]');
    var copyButton = event.target.closest('[data-copy-comment]');
    var replyButton = event.target.closest('[data-reply]');
    var doneButton = event.target.closest('[data-mark-done]');
    var priorityFilter = event.target.closest('[data-priority-filter]');
    var typeFilter = event.target.closest('[data-type-filter]');
    if (close) closePanel();
    if (sectionToggle) {
      var key = sectionToggle.getAttribute('data-section-toggle');
      state.collapsedGroups[key] = sectionToggle.getAttribute('aria-expanded') !== 'true';
      renderPanel();
    }
    if (summaryFilter) {
      applySummaryFilter(summaryFilter.getAttribute('data-summary-filter'));
      renderPanel();
      renderPins();
    }
    if (priorityFilter) {
      var nextPriority = priorityFilter.getAttribute('data-priority-filter') || 'all';
      state.activeTab = 'all';
      state.filters.priority = state.filters.priority === nextPriority ? 'all' : nextPriority;
      renderPanel();
      renderPins();
    }
    if (typeFilter) {
      state.filters.type = typeFilter.getAttribute('data-type-filter') || 'all';
      renderPanel();
      renderPins();
    }
    if (jumpButton) {
      var jumpComment = commentFromEventTarget(jumpButton);
      if (jumpComment) {
        state.openThreadId = jumpComment.comment_id;
        jumpToComment(jumpComment);
        renderPanel();
      }
    }
    if (copyButton) {
      var copyComment = commentFromEventTarget(copyButton);
      if (copyComment) copyCommentLink(copyComment, copyButton);
    }
    if (replyButton) {
      var replyComment = commentFromEventTarget(replyButton);
      var replyCard = replyButton.closest('.proofment-website-client-feedback-comment-card');
      if (replyComment && replyCard) {
        state.openThreadId = replyComment.comment_id;
        openReply(replyCard, replyComment);
      }
    }
    if (doneButton) {
      var doneComment = commentFromEventTarget(doneButton);
      if (doneComment) markDone(doneComment);
    }
    if (emptyFeedback) {
      closePanel();
      startCommentMode();
    }
  });

  function copyCommentLink(comment, button) {
    var url;
    try {
      url = new URL(comment.page_url, window.location.href);
      if (url.origin !== window.location.origin) throw new Error('invalid');
      ['proofment', 'proofment_website_client_feedback_review', 'proofment_website_client_feedback_admin_comment', 'proofment_comment'].forEach(function (key) { url.searchParams.delete(key); });
      url.searchParams.set('proofment_comment', String(comment.comment_id));
    } catch (e) { return; }
    var value = url.toString();
    function fallback() { window.prompt('Copy this comment link:', value); }
    if (!navigator.clipboard || !window.isSecureContext) { fallback(); return; }
    navigator.clipboard.writeText(value).then(function () {
      button.textContent = 'Copied';
      window.setTimeout(function () { button.textContent = '\u{1f517} Copy link'; }, 2500);
    }).catch(fallback);
  }

  function closeRoundSummary() {
    var summary = root.querySelector('[data-round-summary]');
    if (summary) summary.remove();
    var url = new URL(window.location.href);
    if (url.searchParams.has('proofment_summary')) {
      url.searchParams.delete('proofment_summary');
      window.history.replaceState({}, '', url.toString());
    }
  }

  function openRoundSummary(requestedRound) {
    var previous = root.querySelector('[data-round-summary]');
    if (previous) previous.remove();
    closePanel();
    var summary = document.createElement('aside');
    summary.className = 'proofment-website-client-feedback-panel is-open';
    summary.setAttribute('data-round-summary', '');
    summary.setAttribute('aria-label', 'Round summary');
    summary.innerHTML = '<header><h2>Round summary</h2><button type="button">Close</button></header><div role="status">Loading pages…</div>';
    root.appendChild(summary);
    var close = summary.querySelector('button');
    close.focus();
    close.onclick = function () {
      closeRoundSummary();
      var trigger = root.querySelector('[data-action="round-summary"]');
      if (trigger) trigger.focus();
    };
    var path = 'review/summary?current_url=' + encodeURIComponent(window.location.href) +
      '&round=' + encodeURIComponent(requestedRound || cfg.activeSessionId);
    var body = summary.querySelector('[role="status"]');
    window.fetch(freshUrl(path), {
      headers: { 'X-Proofment-Reviewer': cfg.reviewerSecret }, cache: 'no-store', credentials: 'same-origin'
    }).then(function (res) {
      if (!res.ok) throw new Error('Unable to open this round summary.');
      return res.json();
    }).then(function (data) {
      summary.querySelector('h2').textContent = data.name;
      body.textContent = data.pages.length ? '' : 'There are no pages in this round yet.';
      data.pages.forEach(function (page) {
        var row = document.createElement('article');
        row.className = 'proofment-website-client-feedback-comment-card';
        var link = document.createElement('a');
        var url = new URL(page.url);
        if (url.origin !== window.location.origin) return;
        if (page.thread) url.searchParams.set('proofment_comment', page.thread);
        link.href = url.toString();
        link.textContent = page.page;
        var details = document.createElement('p');
        details.textContent = label(page.status) + ' · ' + page.open + ' open · ' + page.resolved + ' resolved' +
          (page.updated_at ? ' · ' + page.updated_at : '');
        row.appendChild(link);
        row.appendChild(details);
        body.appendChild(row);
      });
    }).catch(function () {
      body.textContent = 'This summary is unavailable. ';
      var access = document.createElement('button');
      access.textContent = 'Enter private review link';
      access.onclick = function () { summary.remove(); window.ProofmentWebsiteClientFeedbackRequestAccess(); };
      body.appendChild(access);
    });
  }

  function openSharedComment() {
    var raw = new URL(window.location.href).searchParams.get('proofment_comment');
    if (!raw) return;
    var comment = /^[1-9][0-9]*$/.test(raw) ? state.comments.find(function (item) { return String(item.comment_id) === raw; }) : null;
    if (!comment) {
      var notice = document.createElement('div');
      notice.className = 'proofment-website-client-feedback-comment-notice';
      notice.style.cssText = 'position:fixed;z-index:2147483647;top:20px;right:20px;background:#fff;color:#172033;padding:16px;border:1px solid #ccd5e0;border-radius:8px;box-shadow:0 4px 20px #0003';
      notice.innerHTML = '<p>This comment is unavailable in the current review.</p><button type="button" data-access>Enter private review link</button> <button type="button" data-dismiss>Dismiss</button>';
      document.body.appendChild(notice);
      notice.querySelector('[data-dismiss]').onclick = function () { notice.remove(); };
      notice.querySelector('[data-access]').onclick = function () { notice.remove(); if (window.ProofmentWebsiteClientFeedbackRequestAccess) window.ProofmentWebsiteClientFeedbackRequestAccess(); };
      return;
    }
    state.activeTab = comment.status === 'resolved' ? 'resolved' : 'all';
    state.filters = { type: 'all', priority: 'all' };
    state.search = '';
    state.openThreadId = comment.comment_id;
    openPanel();
    renderPins();
    jumpToComment(comment);
  }

  document.addEventListener('click', openComposer, true);
  document.addEventListener('mousemove', function (event) {
    updateCursorLabel(event);
  });
  window.addEventListener('scroll', schedulePositionPins, { passive: true });
  window.addEventListener('resize', function () {
    updateAdminOffset();
    state.selectorCache = {};
    schedulePositionPins();
  });

  function updateAdminOffset() {
    var adminBar = document.getElementById('wpadminbar');
    var height = 0;
    if (adminBar) {
      height = Math.ceil(adminBar.getBoundingClientRect().height || 0);
    }
    document.documentElement.style.setProperty('--proofment-website-client-feedback-admin-offset', height + 'px');
  }

  function applyCriticalLayoutStyles() {
    if (!root || !bar) return;
    Object.assign(root.style, {
      position: 'fixed',
      inset: '0',
      width: '0',
      height: '0',
      minWidth: '0',
      minHeight: '0',
      overflow: 'visible',
      pointerEvents: 'none',
      zIndex: '2147482000'
    });

    Object.assign(bar.style, {
      position: 'fixed',
      left: '50%',
      right: 'auto',
      top: cfg.settings && cfg.settings.toolbar_position === 'top' ? 'calc(var(--proofment-website-client-feedback-admin-offset, 0px) + 18px)' : 'auto',
      bottom: cfg.settings && cfg.settings.toolbar_position === 'top' ? 'auto' : '18px',
      transform: 'translateX(-50%)',
      pointerEvents: 'auto',
      zIndex: '2147483000',
      maxWidth: 'calc(100vw - 32px)'
    });
  }

  function applyHelperCriticalStyles(helper) {
    if (!helper) return;
    Object.assign(helper.style, {
      position: 'fixed',
      left: '50%',
      top: '50%',
      right: 'auto',
      bottom: 'auto',
      transform: 'translate(-50%, -50%)',
      width: 'min(460px, calc(100vw - 40px))',
      maxWidth: 'calc(100vw - 40px)',
      boxSizing: 'border-box',
      pointerEvents: 'auto',
      zIndex: '2147482999'
    });
  }

  function applyCursorCriticalStyles() {
    if (!cursorLabel) return;
    Object.assign(cursorLabel.style, {
      position: 'fixed',
      pointerEvents: 'none',
      zIndex: '2147483002'
    });
  }

  function hideCursorLabel() {
    if (!cursorLabel) return;
    cursorLabel.hidden = true;
    cursorLabel.style.left = '-9999px';
    cursorLabel.style.top = '-9999px';
  }

  function shouldShowCursorLabel(event) {
    if (!cursorLabel || state.mode !== 'comment') return false;
    if (state.panelOpen) return false;
    if (root.querySelector('.proofment-website-client-feedback-composer')) return false;
    if (root.querySelector('.proofment-website-client-feedback-reply-modal')) return false;
    if (root.querySelector('.proofment-website-client-feedback-approval')) return false;
    if (root.querySelector('.proofment-website-client-feedback-helper')) return false;
    if (!event || !event.target || !event.target.closest) return false;
    if (event.target.closest('.proofment-website-client-feedback-layer')) return false;
    return true;
  }

  function updateCursorLabel(event) {
    if (!shouldShowCursorLabel(event)) {
      hideCursorLabel();
      return;
    }
    applyCursorCriticalStyles();
    cursorLabel.hidden = false;
    cursorLabel.style.left = event.clientX + 14 + 'px';
    cursorLabel.style.top = event.clientY + 14 + 'px';
  }
  document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape') {
      cancelCommentMode();
      closePanel();
      var approval = root.querySelector('.proofment-website-client-feedback-approval');
      if (approval) approval.remove();
    }
  });

  function selectorFor(el) {
    if (!el || !el.tagName) return '';
    var parts = [];
    var node = el;

    while (node && node.nodeType === 1 && parts.length < 6 && !node.classList.contains('proofment-website-client-feedback-layer')) {
      var part = selectorSegment(node);
      if (!part) break;
      parts.unshift(part);
      if (node.id) break;
      node = node.parentElement;
    }

    return parts.join(' > ').slice(0, 255);
  }

  function selectorSegment(node) {
    if (!node || !node.tagName) return '';

    var tag = node.tagName.toLowerCase();

    if (node.id) {
      return tag + '#' + cssEscapeIdentifier(node.id);
    }

    var part = tag;
    var classNames = stableClassNames(node);
    if (classNames.length) {
      part += '.' + classNames.map(cssEscapeIdentifier).join('.');
    }

    var parent = node.parentElement;
    if (parent) {
      var siblings = Array.prototype.filter.call(parent.children, function (child) {
        return child.tagName === node.tagName;
      });
      if (siblings.length > 1) {
        part += ':nth-of-type(' + String(siblings.indexOf(node) + 1) + ')';
      }
    }

    return part;
  }

  function stableClassNames(node) {
    if (!node.classList || !node.classList.length) return [];

    return Array.prototype.filter.call(node.classList, function (className) {
      return className &&
        className.indexOf('proofment-website-client-feedback-') !== 0 &&
        !/\d{3,}/.test(className) &&
        className.length < 40;
    }).slice(0, 2);
  }

  function cssEscapeIdentifier(value) {
    if (window.CSS && typeof window.CSS.escape === 'function') {
      return window.CSS.escape(String(value));
    }

    return String(value).replace(/[^A-Za-z0-9\-_]/g, function (match) {
      return '\\' + match;
    });
  }

  function elementLabel(el) {
    if (!el) return '';
    return ((el.getAttribute && (el.getAttribute('aria-label') || el.getAttribute('alt') || el.getAttribute('title'))) || el.textContent || el.tagName || '').trim().slice(0, 140);
  }

  function nearestHeading(el) {
    var node = el;
    while (node && node !== document.body) {
      var heading = node.matches && node.matches('h1,h2,h3,h4,h5,h6') ? node : node.querySelector && node.querySelector('h1,h2,h3,h4,h5,h6');
      if (heading && heading.textContent) return heading.textContent.trim().slice(0, 140);
      node = node.parentElement;
    }
    var headings = Array.prototype.slice.call(document.querySelectorAll('h1,h2,h3,h4,h5,h6'));
    var best = '';
    headings.forEach(function (h) { if (h.getBoundingClientRect().top + window.scrollY <= window.scrollY + 80) best = h.textContent.trim(); });
    return best.slice(0, 140);
  }

  function shortTitle(text) {
    text = String(text || '').trim();
    return text.split(/\s+/).slice(0, 8).join(' ') || 'Feedback';
  }

  function label(value) {
    return String(value || '').replace(/_/g, ' ').replace(/\b\w/g, function (m) { return m.toUpperCase(); });
  }

  function escapeHtml(value) {
    if (utils.escapeHtml) {
      return utils.escapeHtml(value);
    }
    return String(value || '').replace(/[&<>"']/g, function (m) {
      return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' })[m];
    });
  }

  function escapeAttr(value) {
    if (utils.escapeAttr) {
      return utils.escapeAttr(value);
    }
    return escapeHtml(value).replace(/"/g, '&quot;');
  }

  function commentFromEventTarget(target) {
    var card = target && target.closest ? target.closest('[data-comment-id]') : null;
    var commentId = card ? card.getAttribute('data-comment-id') : '';
    if (!commentId) return null;
    for (var i = 0; i < state.comments.length; i += 1) {
      if (String(state.comments[i].comment_id) === String(commentId)) return state.comments[i];
    }
    return null;
  }

  function assignCommentNumbers() {
    state.comments.forEach(function (comment) {
      comment.display_index = parseInt(comment && comment.comment_id ? comment.comment_id : 0, 10) || 0;
    });
  }

  function commentNumber(comment) {
    return parseInt(comment && comment.display_index ? comment.display_index : 0, 10) || 0;
  }

  function compareCommentDatesDesc(a, b) {
    return parseMysqlDate(b && b.created_at ? b.created_at : '') - parseMysqlDate(a && a.created_at ? a.created_at : '');
  }

  function parseMysqlDate(value) {
    if (!value) return 0;
    var isoValue = String(value).replace(' ', 'T');
    var timestamp = Date.parse(isoValue);
    return isNaN(timestamp) ? 0 : timestamp;
  }

  function formatCommentDate(value) {
    var timestamp = parseMysqlDate(value);
    if (!timestamp) return '';
    try {
      return new Date(timestamp).toLocaleString([], {
        month: 'short',
        day: 'numeric',
        year: 'numeric',
        hour: 'numeric',
        minute: '2-digit'
      });
    } catch (e) {
      return String(value);
    }
  }

  function applySummaryFilter(filter) {
    if (filter === 'all') {
      state.activeTab = 'all';
      state.filters.priority = 'all';
      return;
    }
    if (filter === 'resolved') {
      state.activeTab = 'resolved';
      state.filters.priority = 'all';
      return;
    }
    if (filter === 'priority:normal') {
      state.activeTab = 'all';
      state.filters.priority = state.filters.priority === 'normal' ? 'all' : 'normal';
      return;
    }
    if (filter === 'priority:high') {
      state.activeTab = 'all';
      state.filters.priority = state.filters.priority === 'high' ? 'all' : 'high';
      return;
    }
  }

  function reviewerColor(comment) {
    if (comment && comment.status === 'resolved') return '#22c55e';
    return comment && comment.priority === 'high' ? '#f97316' : '#1f6feb';
  }

  try {
    var initialLoad = loadComments();
    if (cfg.adminPreviewComment) {
      openPanel();
      jumpToComment(cfg.adminPreviewComment);
    } else {
      startLiveUpdates();
      var sharedRound = new URL(window.location.href).searchParams.get('proofment_summary');
      if (sharedRound) {
        openRoundSummary(sharedRound);
      } else if (new URL(window.location.href).searchParams.has('proofment_comment')) {
        initialLoad.then(openSharedComment).catch(function () {});
      } else {
        showHelper();
      }
    }
  } catch (e) {}
})();
