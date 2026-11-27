/**
 * bootstrap.js
 *
 * Lightweight frontend bootstrap that detects active Proofment review sessions.
 *
 * License: GPL-2.0-or-later
 */
(function () {
  'use strict';

  var cfg = window.ProofmentWebsiteClientFeedbackBootstrap || {};
  var keys = cfg.storageKeys || {};
  var currentUser = cfg.currentUser || {};
  var secretKey = keys.secret || 'proofment_website_client_feedback_reviewer_secret';
  var reviewerKey = keys.reviewerSessionId || 'proofment_website_client_feedback_reviewer_session_id';
  var activeKey = keys.activeSessionId || 'proofment_website_client_feedback_active_session_id';

  function cookieValue(name) {
    var match = document.cookie.match(new RegExp('(?:^|; )' + name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '=([^;]*)'));
    return match ? decodeURIComponent(match[1]) : '';
  }

  function rememberedIdentity() {
    try {
      var raw = cookieValue('proofment_website_client_feedback_reviewer_identity');
      if (!raw) return null;
      return JSON.parse(window.atob(raw));
    } catch (e) {
      return null;
    }
  }

  function freshUrl(path) {
    var parts = path.split('?');
    var url = new URL(cfg.restUrl, window.location.href);
    if (url.searchParams.has('rest_route')) {
      url.searchParams.set('rest_route', url.searchParams.get('rest_route') + parts[0]);
    } else {
      url.pathname += parts[0];
    }
    new URLSearchParams(parts.slice(1).join('?')).forEach(function (value, key) { url.searchParams.append(key, value); });
    url.searchParams.set('_proofment_website_client_feedback_ts', String(Date.now()));
    return url.toString();
  }

  function clearProofmentStorage() {
    try {
      Object.keys(window.sessionStorage).forEach(function (key) {
        if (key.indexOf('proofment_website_client_feedback_') === 0) {
          window.sessionStorage.removeItem(key);
        }
      });
    } catch (e) {}
  }

  function request(path, payload) {
    var headers = { 'Content-Type': 'application/json' };
    if (cfg.restNonce) {
      headers['X-WP-Nonce'] = cfg.restNonce;
    }
    return window.fetch(freshUrl(path), {
      method: 'POST',
      cache: 'no-store',
      credentials: 'same-origin',
      headers: headers,
      body: JSON.stringify(payload || {})
    }).then(function (res) {
      return res.json().catch(function () { return {}; }).then(function (body) {
        if (!res.ok) {
          var error = new Error(body && body.message ? String(body.message) : 'Proofment request failed');
          error.status = res.status;
          error.body = body;
          throw error;
        }
        return body;
      });
    });
  }

  function adminRequest(path) {
    return window.fetch(freshUrl(path), {
      method: 'GET',
      cache: 'no-store',
      credentials: 'same-origin',
      headers: cfg.adminPreviewNonce ? { 'X-WP-Nonce': cfg.adminPreviewNonce } : {}
    }).then(function (res) {
      if (!res.ok) {
        throw new Error('Proofment request failed');
      }
      return res.json();
    });
  }

  function tokenFromUrl() {
    try {
      var url = new URL(window.location.href);
      return url.searchParams.get('proofment_website_client_feedback_review') || '';
    } catch (e) {
      return '';
    }
  }

  function inviteCodeFromUrl() {
    try {
      var url = new URL(window.location.href);
      return url.searchParams.get('proofment') || '';
    } catch (e) {
      return '';
    }
  }

  function removeTokenFromUrl() {
    try {
      var url = new URL(window.location.href);
      url.searchParams.delete('proofment_website_client_feedback_review');
      url.searchParams.delete('proofment');
      window.history.replaceState({}, document.title, url.toString());
    } catch (e) {}
  }

  function adminCommentIdFromUrl() {
    try {
      var url = new URL(window.location.href);
      return parseInt(url.searchParams.get('proofment_website_client_feedback_admin_comment') || '0', 10) || 0;
    } catch (e) {
      return 0;
    }
  }

  function removeAdminCommentFromUrl() {
    try {
      var url = new URL(window.location.href);
      url.searchParams.delete('proofment_website_client_feedback_admin_comment');
      window.history.replaceState({}, document.title, url.toString());
    } catch (e) {}
  }

  function escapeAttr(value) {
    return String(value || '').replace(/[&<>"']/g, function (m) {
      return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' })[m];
    });
  }

  function hasSharedTarget() {
    var params = new URL(window.location.href).searchParams;
    return params.has('proofment_comment') || params.has('proofment_summary');
  }

  function showCommentAccessPrompt() {
    if (document.querySelector('[data-proofment-comment-access]')) return;
    addIdentityStyles();
    var root = document.createElement('div');
    root.className = 'proofment-website-client-feedback-identity-root';
    root.setAttribute('data-proofment-comment-access', '1');
    root.innerHTML = '<div class="proofment-website-client-feedback-identity-backdrop"></div>' +
      '<form class="proofment-website-client-feedback-identity-modal" aria-label="Access review">' +
      '<h2>Access this review</h2><p>Enter the private review link shared with you to open this review.</p>' +
      '<label>Private review link<input name="invite" type="url" required autocomplete="off"></label>' +
      '<div class="proofment-website-client-feedback-identity-error" role="alert"></div>' +
      '<button type="submit">Continue</button> <button type="button" data-cancel>Cancel</button></form>';
    document.body.appendChild(root);
    var form = root.querySelector('form');
    form.querySelector('input').focus();
    form.querySelector('[data-cancel]').addEventListener('click', function () { root.remove(); });
    form.addEventListener('submit', function (event) {
      event.preventDefault();
      var error = form.querySelector('[role="alert"]');
      var code;
      try {
        var invite = new URL(form.elements.invite.value);
        if (invite.origin !== window.location.origin || !invite.searchParams.get('proofment')) throw new Error('invalid');
        code = invite.searchParams.get('proofment');
        if (!/^[A-Za-z0-9]{8,16}$/.test(code)) throw new Error('invalid');
      } catch (e) {
        error.textContent = 'Enter a valid private review link for this website.';
        return;
      }
      form.querySelector('[type="submit"]').disabled = true;
      bootstrapInvite(code).then(function (result) {
        if (!result || !result.has_invite_access) throw new Error('invalid');
        root.remove();
        if (currentUser && currentUser.isLoggedIn && cfg.restNonce) {
          return exchangeWithCurrentUser('').catch(function () { showIdentityModal(''); });
        }
        showIdentityModal('');
      }).catch(function () {
        form.querySelector('[type="submit"]').disabled = false;
        error.textContent = 'Unable to access this review. Check the private link and try again.';
      });
    });
  }

  window.ProofmentWebsiteClientFeedbackRequestAccess = showCommentAccessPrompt;

  function loadFullLayer(context) {
    if (document.querySelector('.proofment-website-client-feedback-layer')) {
      window.location.reload();
      return;
    }
    cleanupStaleLayer();

    window.ProofmentWebsiteClientFeedbackReview = {
      restUrl: cfg.restUrl,
      restNonce: cfg.restNonce || '',
      reviewerSecret: context.reviewer_secret || window.sessionStorage.getItem(secretKey),
      reviewerSessionId: context.reviewer_session_id || window.sessionStorage.getItem(reviewerKey),
      activeSessionId: context.session_id || window.sessionStorage.getItem(activeKey),
      reviewerName: context.reviewer_name || '',
      reviewerEmail: context.reviewer_email || '',
      identityType: context.identity_type || '',
      settings: context.settings || {},
      adminPreviewComment: context.adminPreviewComment || null,
      adminPreview: !!context.adminPreviewComment,
      clearStorage: clearProofmentStorage
    };

    if (!document.querySelector('link[data-proofment-website-client-feedback-review]')) {
      var link = document.createElement('link');
      link.rel = 'stylesheet';
      link.href = cfg.reviewStyle;
      link.setAttribute('data-proofment-website-client-feedback-review', '1');
      document.head.appendChild(link);
    }

    loadReviewScripts();
  }

  function loadReviewScripts() {
    var scripts = Array.isArray(cfg.reviewScripts) && cfg.reviewScripts.length ? cfg.reviewScripts : [cfg.reviewScript];
    var chain = Promise.resolve();

    scripts.filter(Boolean).forEach(function (src) {
      chain = chain.then(function () {
        return new Promise(function (resolve, reject) {
          if (reviewScriptLoaded(src)) {
            resolve();
            return;
          }

          var script = document.createElement('script');
          script.src = src;
          script.defer = true;
          script.setAttribute('data-proofment-website-client-feedback-review', '1');
          script.setAttribute('data-proofment-website-client-feedback-review-src', src);
          script.onload = resolve;
          script.onerror = reject;
          document.head.appendChild(script);
        });
      });
    });

    chain.catch(function () {});
  }

  function reviewScriptLoaded(src) {
    return Array.prototype.some.call(document.querySelectorAll('script[data-proofment-website-client-feedback-review-src]'), function (script) {
      return script.getAttribute('data-proofment-website-client-feedback-review-src') === src;
    });
  }

  function cleanupStaleLayer() {
    try {
      document.querySelectorAll('.proofment-website-client-feedback-toolbar, .proofment-website-client-feedback-summary').forEach(function (node) {
        node.remove();
      });
      document.querySelectorAll('script[data-proofment-website-client-feedback-review], link[data-proofment-website-client-feedback-review]').forEach(function (node) {
        node.remove();
      });
    } catch (e) {}
  }

  function showIdentityModal(rawToken) {
    var remembered = rememberedIdentity() || {};
    var root = document.createElement('div');
    root.className = 'proofment-website-client-feedback-identity-root';
    root.innerHTML = '' +
      '<div class="proofment-website-client-feedback-identity-backdrop"></div>' +
      '<form class="proofment-website-client-feedback-identity-modal" aria-label="Proofment reviewer details">' +
      '<span class="proofment-website-client-feedback-identity-eyebrow">Private review</span>' +
      '<h2>Start Proofment review</h2>' +
      '<p>This link opens a private feedback mode for this website. Enter your name so comments stay organized.</p>' +
      '<label>Name<input name="name" required autocomplete="name" value="' + escapeAttr(remembered.name || '') + '"></label>' +
      '<label>Email<input name="email" type="email" autocomplete="email" value="' + escapeAttr(remembered.email || '') + '"></label>' +
      '<label class="proofment-website-client-feedback-remember"><input name="remember" type="checkbox" checked> Remember me on this browser</label>' +
      '<div class="proofment-website-client-feedback-identity-error" role="alert"></div>' +
      '<button type="submit">Continue</button>' +
      '</form>';

    document.body.appendChild(root);
    var form = root.querySelector('form');
    var first = root.querySelector('input[name="name"]');
    var error = root.querySelector('.proofment-website-client-feedback-identity-error');
    if (first) {
      first.focus();
    }

    form.addEventListener('submit', function (event) {
      event.preventDefault();
      error.textContent = '';
      form.classList.add('is-loading');
      var name = form.elements.name.value.trim();
      var email = form.elements.email.value.trim();
      if (!name) {
        form.classList.remove('is-loading');
        error.textContent = 'Name is required.';
        return;
      }
      request('review/exchange', {
        token: rawToken,
        current_url: window.location.href,
        name: name,
        email: email,
        remember: form.elements.remember.checked
      }).then(function (data) {
        window.sessionStorage.setItem(secretKey, data.reviewer_secret);
        window.sessionStorage.setItem(reviewerKey, String(data.reviewer_session_id));
        window.sessionStorage.setItem(activeKey, String(data.session_id));
        removeTokenFromUrl();
        root.remove();
        loadFullLayer(data);
      }).catch(function () {
        form.classList.remove('is-loading');
        clearProofmentStorage();
        error.textContent = 'Invalid or expired review session.';
      });
    });
  }

  function exchangeWithCurrentUser(rawToken) {
    return request('review/exchange', {
      token: rawToken,
      current_url: window.location.href,
      use_current_user: true
    }).then(function (data) {
      window.sessionStorage.setItem(secretKey, data.reviewer_secret);
      window.sessionStorage.setItem(reviewerKey, String(data.reviewer_session_id));
      window.sessionStorage.setItem(activeKey, String(data.session_id));
      removeTokenFromUrl();
      loadFullLayer(data);
      return true;
    });
  }

  function inviteState() {
    return request('review/invite-state', {
      current_url: window.location.href
    });
  }

  function bootstrapInvite(inviteCode) {
    return request('review/invite-bootstrap', {
      invite_code: inviteCode,
      current_url: window.location.href
    });
  }

  function validateExistingSession(options) {
    options = options || {};
    var secret = '';
    try {
      secret = window.sessionStorage.getItem(secretKey) || '';
    } catch (e) {
      return Promise.reject(e);
    }

    if (!secret && !cfg.hasReviewerCookie && document.cookie.indexOf('proofment_website_client_feedback_has_reviewer=1') === -1) {
      return Promise.resolve(false);
    }

    return request(secret ? 'review/validate' : 'review/validate-cookie', {
      reviewer_secret: secret,
      current_url: window.location.href
    }).then(function (data) {
      if (data.reviewer_secret) {
        window.sessionStorage.setItem(secretKey, data.reviewer_secret);
      }
      window.sessionStorage.setItem(reviewerKey, String(data.reviewer_session_id));
      window.sessionStorage.setItem(activeKey, String(data.session_id));
      if (options.removeToken) {
        removeTokenFromUrl();
      }
      loadFullLayer(data);
      return true;
    }).catch(function () {
      clearProofmentStorage();
      if (options.silentFailure) {
        return false;
      }
      throw new Error('Proofment request failed');
    });
  }

  function addIdentityStyles() {
    if (document.getElementById('proofment-website-client-feedback-identity-styles')) {
      return;
    }
    var style = document.createElement('style');
    style.id = 'proofment-website-client-feedback-identity-styles';
    style.textContent = '.proofment-website-client-feedback-identity-root{position:fixed;z-index:2147483000;inset:0;font-family:system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif}.proofment-website-client-feedback-identity-backdrop{position:absolute;inset:0;background:rgba(10,18,34,.56);backdrop-filter:blur(3px)}.proofment-website-client-feedback-identity-modal{position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);width:min(440px,calc(100vw - 32px));background:#fff;border:1px solid #cfd9e6;border-radius:16px;box-shadow:0 30px 100px rgba(15,23,42,.32);padding:24px;color:#172033}.proofment-website-client-feedback-identity-eyebrow{display:inline-flex;align-items:center;margin:0 0 10px;padding:5px 10px;border-radius:999px;background:#eaf2ff;color:#1f4fa3;font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.04em}.proofment-website-client-feedback-identity-modal h2{margin:0 0 8px;font-size:26px;line-height:1.12}.proofment-website-client-feedback-identity-modal p{margin:0 0 18px;color:#445468;font-size:15px;line-height:1.45}.proofment-website-client-feedback-identity-modal label{display:block;font-size:13px;font-weight:700;margin:12px 0;color:#172033}.proofment-website-client-feedback-identity-modal input:not([type=checkbox]){display:block;width:100%;box-sizing:border-box;margin-top:6px;border:1px solid #b8c2cf;border-radius:10px;padding:11px 12px;font:inherit}.proofment-website-client-feedback-identity-modal .proofment-website-client-feedback-remember{display:flex;gap:8px;align-items:center;font-weight:500}.proofment-website-client-feedback-identity-modal button{border:0;border-radius:10px;background:#1f6feb;color:#fff;padding:11px 16px;font-weight:700;cursor:pointer}.proofment-website-client-feedback-identity-modal.is-loading button{opacity:.72;pointer-events:none}.proofment-website-client-feedback-identity-modal.is-loading button::after{content:\" Starting...\"}.proofment-website-client-feedback-identity-error{min-height:20px;color:#b42318;font-size:13px;margin:8px 0}';
    document.head.appendChild(style);
  }

  var token = tokenFromUrl();
  var inviteCode = inviteCodeFromUrl();
  if (token) {
    validateExistingSession({ removeToken: true, silentFailure: true }).then(function (restored) {
      if (restored) {
        return;
      }
      if (currentUser && currentUser.isLoggedIn && cfg.restNonce) {
        exchangeWithCurrentUser(token).catch(function () {
          addIdentityStyles();
          showIdentityModal(token);
        });
        return;
      }
      addIdentityStyles();
      showIdentityModal(token);
    }).catch(function () {
      if (currentUser && currentUser.isLoggedIn && cfg.restNonce) {
        exchangeWithCurrentUser(token).catch(function () {
          addIdentityStyles();
          showIdentityModal(token);
        });
        return;
      }
      addIdentityStyles();
      showIdentityModal(token);
    });
    return;
  }

  if (inviteCode) {
    bootstrapInvite(inviteCode).then(function (state) {
      removeTokenFromUrl();

      if (!state || !state.has_invite_access) {
        clearProofmentStorage();
        return false;
      }

      if (currentUser && currentUser.isLoggedIn && cfg.restNonce) {
        return exchangeWithCurrentUser('').catch(function () {
          addIdentityStyles();
          showIdentityModal('');
        });
      }

      addIdentityStyles();
      showIdentityModal('');
      return true;
    }).catch(function () {
      clearProofmentStorage();
      removeTokenFromUrl();
    });
    return;
  }

  var adminCommentId = adminCommentIdFromUrl();
  if (adminCommentId && cfg.adminPreviewNonce) {
    adminRequest('admin/comments/' + adminCommentId + '/preview').then(function (comment) {
      loadFullLayer({
        adminPreviewComment: comment
      });
    }).catch(function () {
      removeAdminCommentFromUrl();
    });
    return;
  }

  validateExistingSession({ silentFailure: true }).then(function (restored) {
    if (restored) {
      return false;
    }

    if (!cfg.hasInviteAccess && !cookieValue('proofment_website_client_feedback_has_invite')) {
      if (hasSharedTarget()) showCommentAccessPrompt();
      return false;
    }
    return inviteState().then(function (state) {
      if (!state || !state.has_invite_access) {
        if (hasSharedTarget()) showCommentAccessPrompt();
        return false;
      }

      if (currentUser && currentUser.isLoggedIn && cfg.restNonce) {
        return exchangeWithCurrentUser('').catch(function () {
          addIdentityStyles();
          showIdentityModal('');
        });
      }

      addIdentityStyles();
      showIdentityModal('');
      return true;
    });
  }).catch(function () {
    if (hasSharedTarget()) showCommentAccessPrompt();
  });
})();
