/**
 * proofment-website-client-feedback-review-targets.js
 *
 * Pin positioning, target highlighting, and jump-to-comment helpers.
 *
 * License: GPL-2.0-or-later
 */
(function () {
  'use strict';

  var modules = window.ProofmentWebsiteClientFeedbackReviewModules = window.ProofmentWebsiteClientFeedbackReviewModules || {};

  modules.createTargetManager = function (options) {
    options = options || {};

    var state = options.state;
    var root = options.root;
    var pinsRoot = options.pinsRoot;
    var resolveSelector = options.resolveSelector;
    var clampViewport = options.clampViewport;
    var controlsReserveHeight = options.controlsReserveHeight;

    function schedulePositionPins() {
      if (state.pinFrame) return;
      state.pinFrame = window.requestAnimationFrame(function () {
        state.pinFrame = 0;
        positionPins();
      });
    }

    function positionPins() {
      if (!pinsRoot) return;
      var docWidth = Math.max(document.documentElement.clientWidth, window.innerWidth);
      var docHeight = Math.max(document.documentElement.scrollHeight, document.body.scrollHeight, window.innerHeight);
      pinsRoot.querySelectorAll('.proofment-website-client-feedback-pin').forEach(function (pin) {
        var x = parseFloat(pin.getAttribute('data-x-percent') || '0');
        var y = parseFloat(pin.getAttribute('data-y-percent') || '0');
        var pageX = parseFloat(pin.getAttribute('data-page-x') || '');
        var pageY = parseFloat(pin.getAttribute('data-page-y') || '');
        var selector = pin.getAttribute('data-selector') || '';
        var elementX = parseFloat(pin.getAttribute('data-element-x-percent') || '');
        var elementY = parseFloat(pin.getAttribute('data-element-y-percent') || '');
        var coords = coordinatesForPin(selector, elementX, elementY, pageX, pageY, x, y, docWidth, docHeight);
        pin.style.left = coords.left + 'px';
        pin.style.top = coords.top + 'px';
      });
    }

    function coordinatesForPin(selector, elementX, elementY, pageX, pageY, xPercent, yPercent, docWidth, docHeight) {
      var pageTarget = savedPageTarget(pageX, pageY);
      var selectorTarget = selectorPageTarget(selector, elementX, elementY);

      if (selectorTarget && selectorMatchesSavedPosition(selectorTarget, pageTarget)) {
        return {
          left: clampViewport(selectorTarget.pageLeft - window.scrollX, 12, window.innerWidth - 12),
          top: clampViewport(selectorTarget.pageTop - window.scrollY, 12, window.innerHeight - 12),
          source: 'selector'
        };
      }

      if (pageTarget) {
        return {
          left: clampViewport(pageTarget.pageLeft - window.scrollX, 12, window.innerWidth - 12),
          top: clampViewport(pageTarget.pageTop - window.scrollY, 12, window.innerHeight - 12),
          source: 'page'
        };
      }

      return {
        left: clampViewport(docWidth * (xPercent / 100), 12, window.innerWidth - 12),
        top: clampViewport(docHeight * (yPercent / 100) - window.scrollY, 12, window.innerHeight - 12),
        source: 'percent'
      };
    }

    function jumpToComment(comment) {
      var target = resolveCommentTarget(comment);
      var reserve = controlsReserveHeight() + 28;
      var destination = Math.max(0, target.pageTop - reserve);
      window.scrollTo({ top: destination, behavior: 'smooth' });
      waitForScrollSettled(function () {
        highlightSpot(comment);
      });
    }

    function highlightSpot(comment) {
      var target = resolveCommentTarget(comment);
      var element = target.element;
      if (element) {
        element.classList.add('proofment-website-client-feedback-target-highlight');
        window.setTimeout(function () {
          element.classList.remove('proofment-website-client-feedback-target-highlight');
        }, 2000);
      }

      var viewportLeft = clampViewport(target.pageLeft - window.scrollX, 18, window.innerWidth - 18);
      var viewportTop = clampViewport(target.pageTop - window.scrollY, 18, window.innerHeight - 18);
      var marker = document.createElement('div');
      marker.className = 'proofment-website-client-feedback-highlight';
      marker.style.left = viewportLeft + 'px';
      marker.style.top = viewportTop + 'px';
      root.appendChild(marker);
      var pins = pinsRoot.querySelectorAll('.proofment-website-client-feedback-pin');
      pins.forEach(function (pin) {
        var ids = (pin.getAttribute('data-comment-ids') || '').split(',');
        if (ids.indexOf(String(comment.comment_id)) !== -1) {
          pin.classList.add('is-highlighted');
          window.setTimeout(function () { pin.classList.remove('is-highlighted'); }, 2000);
        }
      });
      window.setTimeout(function () { marker.remove(); }, 2000);
    }

    function resolveCommentTarget(comment) {
      var selector = String(comment.dom_selector || '');
      var elementX = parseFloat(comment.element_x_percent || '');
      var elementY = parseFloat(comment.element_y_percent || '');
      var pageX = parseFloat(comment.page_x || '');
      var pageY = parseFloat(comment.page_y || '');
      var xPercent = parseFloat(comment.x_percent || 0);
      var yPercent = parseFloat(comment.y_percent || 0);
      var docWidth = Math.max(document.documentElement.scrollWidth, document.body.scrollWidth, window.innerWidth);
      var docHeight = Math.max(document.documentElement.scrollHeight, document.body.scrollHeight, window.innerHeight);
      var pageTarget = savedPageTarget(pageX, pageY);
      var selectorTarget = selectorPageTarget(selector, elementX, elementY);

      if (selectorTarget && selectorMatchesSavedPosition(selectorTarget, pageTarget)) {
        return selectorTarget;
      }

      if (pageTarget) return pageTarget;

      return {
        pageLeft: docWidth * (xPercent / 100),
        pageTop: docHeight * (yPercent / 100),
        element: null,
        source: 'percent'
      };
    }

    function savedPageTarget(pageX, pageY) {
      if (!(isFinite(pageX) && isFinite(pageY) && pageX > 0 && pageY > 0)) {
        return null;
      }

      return {
        pageLeft: pageX,
        pageTop: pageY,
        element: null,
        source: 'page'
      };
    }

    function selectorPageTarget(selector, elementX, elementY) {
      var element = resolveSelector(selector);
      if (!(element && isFinite(elementX) && isFinite(elementY))) {
        return null;
      }

      var rect = element.getBoundingClientRect();
      if (!(rect.width > 0 && rect.height > 0)) {
        return null;
      }

      return {
        pageLeft: window.scrollX + rect.left + rect.width * elementX,
        pageTop: window.scrollY + rect.top + rect.height * elementY,
        element: element,
        source: 'selector'
      };
    }

    function selectorMatchesSavedPosition(selectorTarget, pageTarget) {
      if (!selectorTarget) return false;
      if (!pageTarget) return true;

      var deltaX = selectorTarget.pageLeft - pageTarget.pageLeft;
      var deltaY = selectorTarget.pageTop - pageTarget.pageTop;
      var distance = Math.sqrt(deltaX * deltaX + deltaY * deltaY);
      var threshold = selectorDistanceThreshold();

      return distance <= threshold;
    }

    function selectorDistanceThreshold() {
      var edge = Math.max(window.innerWidth || 0, window.innerHeight || 0);
      return Math.max(120, Math.min(360, edge * 0.2));
    }

    function waitForScrollSettled(callback) {
      var lastY = window.scrollY;
      var stableFrames = 0;
      var maxFrames = 90;
      var frameCount = 0;

      function check() {
        frameCount += 1;
        var currentY = window.scrollY;
        if (Math.abs(currentY - lastY) < 2) {
          stableFrames += 1;
        } else {
          stableFrames = 0;
        }
        lastY = currentY;

        if (stableFrames >= 6 || frameCount >= maxFrames) {
          callback();
          return;
        }

        window.requestAnimationFrame(check);
      }

      window.requestAnimationFrame(check);
    }

    return {
      schedulePositionPins: schedulePositionPins,
      jumpToComment: jumpToComment,
      resolveCommentTarget: resolveCommentTarget
    };
  };
})();
