/**
 * Feuer-Kontaktform – motion helpers for the desk apps (no build step).
 *
 * Short, purposeful animations built on the Web Animations API:
 *   - sendTo():   a removed ticket shrinks and is thrown into the target
 *                 (Papierkorb, Archiv, Spam) in the views navigation
 *   - collapse(): an element shrinks to zero height and fades out
 *   - enter():    an element grows in and slides into place (new items)
 *   - flip():     rows that changed place glide to their new position
 *   - bump():     a counter or icon gives a short pulse
 *
 * Everything respects prefers-reduced-motion: then elements change
 * instantly (or with a plain, very short fade) and promises resolve at once.
 */
(function () {
  'use strict';

  var media = window.matchMedia ? window.matchMedia('(prefers-reduced-motion: reduce)') : null;
  var EASE_OUT = 'cubic-bezier(.2, .8, .2, 1)';
  var EASE_IN = 'cubic-bezier(.55, 0, .75, .1)';

  function reduced() { return !!(media && media.matches); }

  /** Removes a flying copy, and the layer once it is empty. */
  function removeGhost(ghost) {
    var parent = ghost.parentNode;
    if (!parent) { return; }
    parent.removeChild(ghost);
    if (!parent.children.length && parent.parentNode) { parent.parentNode.removeChild(parent); }
  }

  /** Layer outside the React roots for flying copies, styled like the app. */
  function layer() {
    var node = document.querySelector('.fk-motion-layer');
    if (!node) {
      node = document.createElement('div');
      node.className = 'fk-ui fk-motion-layer';
      node.setAttribute('aria-hidden', 'true');
      document.body.appendChild(node);
    }
    return node;
  }
  function canAnimate(node) { return !!(node && node.animate) && !reduced(); }

  function finished(animation) {
    if (!animation) { return Promise.resolve(); }
    if (animation.finished) { return animation.finished.catch(function () { /* cancelled */ }); }
    return new Promise(function (resolve) { animation.onfinish = resolve; animation.oncancel = resolve; });
  }

  /** True when the element is rendered and has a size (not display:none). */
  function visible(node) {
    if (!node || !node.getBoundingClientRect) { return false; }
    var r = node.getBoundingClientRect();
    return r.width > 0 && r.height > 0;
  }

  /** Shrinks an element to zero height (keeps it in the DOM; React removes it later). */
  function collapse(node, options) {
    options = options || {};
    if (!node) { return Promise.resolve(); }
    if (!canAnimate(node)) {
      node.style.display = 'none';
      return Promise.resolve();
    }
    var style = window.getComputedStyle(node);
    var height = node.getBoundingClientRect().height;
    node.style.overflow = 'hidden';
    var animation = node.animate([
      { height: height + 'px', paddingTop: style.paddingTop, paddingBottom: style.paddingBottom, marginTop: style.marginTop, marginBottom: style.marginBottom, opacity: options.keepOpacity ? 1 : 1 },
      { height: '0px', paddingTop: '0px', paddingBottom: '0px', marginTop: '0px', marginBottom: '0px', borderBottomWidth: '0px', opacity: 0 }
    ], { duration: options.duration || 240, delay: options.delay || 0, easing: EASE_OUT, fill: 'forwards' });
    return finished(animation);
  }

  /** Short pulse for counters and icons. */
  function bump(node, options) {
    options = options || {};
    if (!canAnimate(node)) { return Promise.resolve(); }
    var frames = options.shake
      ? [{ transform: 'rotate(0)' }, { transform: 'rotate(-14deg) scale(1.2)' }, { transform: 'rotate(10deg) scale(1.15)' }, { transform: 'rotate(-4deg) scale(1.05)' }, { transform: 'rotate(0) scale(1)' }]
      : [{ transform: 'scale(1)' }, { transform: 'scale(1.3)' }, { transform: 'scale(1)' }];
    return finished(node.animate(frames, { duration: options.duration || 420, easing: 'ease-out' }));
  }

  /**
   * Throws a ticket row into a navigation target: the row is squeezed,
   * lifted and flies in an arc into the target, which then wobbles.
   * The place in the list closes at the same time.
   *
   * Returns { done: Promise, restore: function } – restore() undoes the
   * visual change if the server refused the action.
   */
  function sendTo(node, target, options) {
    options = options || {};
    var handle = { done: Promise.resolve(), restore: function () {} };
    if (!node) { return handle; }

    if (!canAnimate(node)) {
      var previousOpacity = node.style.opacity;
      node.style.opacity = '0.4';
      handle.restore = function () { node.style.opacity = previousOpacity; };
      return handle;
    }

    var from = node.getBoundingClientRect();
    var ghost = node.cloneNode(true);
    ghost.removeAttribute('id');
    ghost.setAttribute('aria-hidden', 'true');
    ghost.classList.add('fk-motion-ghost');
    ghost.style.cssText += ';position:fixed;left:' + from.left + 'px;top:' + from.top + 'px;width:' + from.width + 'px;height:' + from.height + 'px;margin:0;';
    layer().appendChild(ghost);

    node.setAttribute('data-leaving', '1');
    node.style.visibility = 'hidden';
    var collapsing = collapse(node, { delay: 120, duration: 260 });

    var flight;
    if (visible(target)) {
      var to = target.getBoundingClientRect();
      var dx = (to.left + to.width / 2) - (from.left + from.width / 2);
      var dy = (to.top + to.height / 2) - (from.top + from.height / 2);
      var lift = Math.min(-40, dy * 0.25 - 40);
      flight = ghost.animate([
        { transform: 'translate(0, 0) scale(1, 1) rotate(0)', opacity: 1, borderRadius: '4px', offset: 0 },
        { transform: 'translate(0, 0) scale(.96, .72)', opacity: 1, borderRadius: '10px', offset: 0.18 },
        { transform: 'translate(' + (dx * 0.45) + 'px, ' + (dy * 0.45 + lift) + 'px) scale(.42, .32) rotate(-6deg)', opacity: 0.95, borderRadius: '14px', offset: 0.55 },
        { transform: 'translate(' + dx + 'px, ' + dy + 'px) scale(.04, .04) rotate(-14deg)', opacity: 0.2, borderRadius: '50%', offset: 1 }
      ], { duration: options.duration || 680, easing: 'cubic-bezier(.45, .05, .55, .95)', fill: 'forwards' });
    } else {
      // Target hidden (narrow screens): shrink and drop out of view.
      flight = ghost.animate([
        { transform: 'translateY(0) scale(1)', opacity: 1 },
        { transform: 'translateY(-6px) scale(.94, .8)', opacity: 1, offset: 0.25 },
        { transform: 'translateY(60px) scale(.6) rotate(-4deg)', opacity: 0 }
      ], { duration: 420, easing: EASE_IN, fill: 'forwards' });
    }

    var flown = finished(flight).then(function () {
      removeGhost(ghost);
      if (visible(target)) {
        var icon = target.querySelector('.dashicons') || target;
        bump(icon, { shake: true });
        target.classList.add('is-receiving');
        setTimeout(function () { target.classList.remove('is-receiving'); }, 700);
      }
    });

    handle.done = Promise.all([flown, collapsing]);
    handle.restore = function () {
      removeGhost(ghost);
      if (node.getAnimations) { node.getAnimations().forEach(function (a) { a.cancel(); }); }
      node.removeAttribute('data-leaving');
      node.style.visibility = '';
      node.style.overflow = '';
    };
    return handle;
  }

  /** Throws away an element without a target: it is squeezed, drops and its place closes. */
  function discard(node) {
    if (!node) { return Promise.resolve(); }
    if (!canAnimate(node)) { return Promise.resolve(); }
    node.setAttribute('data-leaving', '1');
    node.style.transformOrigin = '50% 100%';
    var squeeze = node.animate([
      { transform: 'scale(1)', opacity: 1 },
      { transform: 'scale(.97, .7)', opacity: 1, offset: 0.3 },
      { transform: 'translateY(24px) scale(.6, .4) rotate(-3deg)', opacity: 0 }
    ], { duration: 320, easing: EASE_IN, fill: 'forwards' });
    return finished(squeeze).then(function () { return collapse(node, { duration: 200 }); });
  }

  /** Grows a new element in: height from 0, slight slide and fade, then a soft highlight. */
  function enter(node, options) {
    options = options || {};
    if (!canAnimate(node)) { return Promise.resolve(); }
    var height = node.getBoundingClientRect().height;
    var style = window.getComputedStyle(node);
    var from = options.from === 'bottom' ? 12 : -12;
    var grow = node.animate([
      { height: options.noHeight ? height + 'px' : '0px', paddingTop: options.noHeight ? style.paddingTop : '0px', paddingBottom: options.noHeight ? style.paddingBottom : '0px', opacity: 0, transform: 'translateY(' + from + 'px)' },
      { height: height + 'px', paddingTop: style.paddingTop, paddingBottom: style.paddingBottom, opacity: 1, transform: 'translateY(0)' }
    ], { duration: options.duration || 360, delay: options.delay || 0, easing: EASE_OUT });
    if (options.highlight !== false) {
      node.classList.add('is-fresh');
      setTimeout(function () { node.classList.remove('is-fresh'); }, 2600);
    }
    return finished(grow);
  }

  /**
   * FLIP for lists: call measure() before a re-render and play() after it.
   * Items are found by [data-flip-key]; moved items glide to their new place.
   */
  function flip(container) {
    var before = {};
    return {
      measure: function () {
        before = {};
        if (!container) { return; }
        Array.prototype.forEach.call(container.querySelectorAll('[data-flip-key]'), function (item) {
          before[item.getAttribute('data-flip-key')] = item.getBoundingClientRect().top;
        });
      },
      play: function () {
        if (!container || reduced()) { return; }
        Array.prototype.forEach.call(container.querySelectorAll('[data-flip-key]'), function (item) {
          var key = item.getAttribute('data-flip-key');
          if (!(key in before) || !item.animate) { return; }
          var delta = before[key] - item.getBoundingClientRect().top;
          if (Math.abs(delta) < 2) { return; }
          item.animate([{ transform: 'translateY(' + delta + 'px)' }, { transform: 'translateY(0)' }], { duration: 320, easing: EASE_OUT });
        });
      }
    };
  }

  /** Moves the underline of a tab list to the selected tab. */
  function tabIndicator(list) {
    if (!list) { return; }
    var selected = list.querySelector('[aria-selected="true"], .is-active');
    var bar = list.querySelector('.fk-tabs__indicator');
    if (!bar) {
      bar = document.createElement('span');
      bar.className = 'fk-tabs__indicator';
      bar.setAttribute('aria-hidden', 'true');
      list.appendChild(bar);
      list.classList.add('has-indicator');
    }
    if (!selected) { bar.style.opacity = '0'; return; }
    var first = !bar.style.width;
    bar.style.transition = first || reduced() ? 'none' : '';
    bar.style.opacity = '1';
    bar.style.width = selected.offsetWidth + 'px';
    bar.style.transform = 'translateX(' + selected.offsetLeft + 'px)';
    if (selected.scrollIntoView && list.scrollWidth > list.clientWidth) {
      selected.scrollIntoView({ block: 'nearest', inline: 'nearest', behavior: reduced() ? 'auto' : 'smooth' });
    }
  }

  window.fkMotion = {
    reduced: reduced, sendTo: sendTo, discard: discard, collapse: collapse, enter: enter, flip: flip, bump: bump, tabIndicator: tabIndicator, visible: visible
  };
})();
