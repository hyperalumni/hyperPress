/**
 * Points NextGEN lightbox anchors at their AVIF sidecar when the browser can decode AVIF.
 *
 * The theme emits `data-avif="<url>"` on an anchor only when a fresh `.avif` sidecar exists.
 * SimpleLightbox keeps the anchor elements and reads `href` each time it opens or navigates,
 * so rewriting `href` early (on load) and again right before a click covers every timing.
 * The markup `href` stays the JPEG. The script rewrites it only after AVIF support is confirmed,
 * and an `error` listener restores the JPEG (and never swaps that anchor again) if the AVIF
 * fails to load, for example when a stale page cache points at a deleted sidecar.
 */
(function () {
  'use strict';

  var JPEG_ATTR = 'data-jpeg-href';
  var FAILED_ATTR = 'data-avif-failed';
  var TEST_AVIF =
    'data:image/avif;base64,AAAAIGZ0eXBhdmlmAAAAAGF2aWZtaWYxbWlhZk1BMUIAAADrbWV0YQAAAAAAAAAhaGRscgAAAAAAAAAAcGljdAAAAAAAAAAAAAAAAAAAAAAOcGl0bQAAAAAAAQAAAB5pbG9jAAAAAEQAAAEAAQAAAAEAAAETAAAAFwAAAChpaW5mAAAAAAABAAAAGmluZmUCAAAAAAEAAGF2MDFDb2xvcgAAAABqaXBycAAAAEtpcGNvAAAAFGlzcGUAAAAAAAAAAQAAAAEAAAAQcGl4aQAAAAADCAgIAAAADGF2MUOBAAwAAAAAE2NvbHJuY2x4AAEADQABgAAAABdpcG1hAAAAAAAAAAEAAQQBAoMEAAAAH21kYXQSAAoIGAAGCAhoDCAyCRgACiiihAAFSA==';

  // null while unknown, then true or false.
  var supported = null;

  function pageShowsAvif() {
    var images = document.images;
    var i;
    var src;
    if (!images) {
      return false;
    }
    for (i = 0; i < images.length; i++) {
      src = images[i].currentSrc;
      if (
        src &&
        images[i].complete &&
        images[i].naturalWidth > 0 &&
        /\.avif$/i.test(src.split('#')[0].split('?')[0])
      ) {
        return true;
      }
    }
    return false;
  }

  function detect(done) {
    var probe;
    if (pageShowsAvif()) {
      done(true);
      return;
    }
    if (typeof Image !== 'function') {
      done(false);
      return;
    }
    probe = new Image();
    probe.addEventListener('load', function () {
      done(probe.width > 0);
    });
    probe.addEventListener('error', function () {
      done(false);
    });
    probe.src = TEST_AVIF;
  }

  function avifOf(anchor) {
    var value = anchor.getAttribute('data-avif');
    return value ? value.replace(/^\s+|\s+$/g, '') : '';
  }

  function resolve(url) {
    var link = document.createElement('a');
    link.href = url;
    return link.href;
  }

  function swap(anchor) {
    var avif = avifOf(anchor);
    var original;
    if (!avif || anchor.hasAttribute(FAILED_ATTR)) {
      return;
    }
    if (anchor.hasAttribute(JPEG_ATTR)) {
      original = anchor.getAttribute(JPEG_ATTR);
    } else {
      original = anchor.getAttribute('href');
      anchor.setAttribute(JPEG_ATTR, original || '');
    }
    if (anchor.getAttribute('href') === avif) {
      return;
    }
    anchor.setAttribute('href', avif);
    ['data-src', 'data-fullsize'].forEach(function (name) {
      if (anchor.hasAttribute(name) && anchor.getAttribute(name) === original) {
        anchor.setAttribute(name, avif);
      }
    });
  }

  // Puts the JPEG back on an anchor whose AVIF failed to load, and never swaps it again.
  function restore(anchor, avifUrl) {
    var jpeg = anchor.getAttribute(JPEG_ATTR);
    anchor.setAttribute(FAILED_ATTR, '1');
    if (jpeg === null) {
      return;
    }
    anchor.setAttribute('href', jpeg);
    ['data-src', 'data-fullsize'].forEach(function (name) {
      if (anchor.hasAttribute(name) && resolve(anchor.getAttribute(name)) === avifUrl) {
        anchor.setAttribute(name, jpeg);
      }
    });
  }

  // Error events do not bubble, so this listener runs in the capture phase.
  function onError(event) {
    var img = event.target;
    var anchors;
    var failedSrc;
    var jpeg = null;
    var i;
    if (!img || img.nodeType !== 1 || img.tagName !== 'IMG' || !img.src) {
      return;
    }
    failedSrc = img.src;
    anchors = document.querySelectorAll('a[' + JPEG_ATTR + ']');
    for (i = 0; i < anchors.length; i++) {
      if (avifOf(anchors[i]) && resolve(avifOf(anchors[i])) === failedSrc) {
        jpeg = anchors[i].getAttribute(JPEG_ATTR);
        restore(anchors[i], failedSrc);
      }
    }
    if (jpeg) {
      img.src = jpeg;
    }
  }

  function swapAll() {
    var anchors = document.querySelectorAll('a[data-avif]');
    var i;
    for (i = 0; i < anchors.length; i++) {
      swap(anchors[i]);
    }
  }

  function swapGroup(anchor) {
    var rel = anchor.getAttribute('rel');
    var anchors;
    var i;
    swap(anchor);
    if (!rel) {
      return;
    }
    anchors = document.querySelectorAll('a[data-avif]');
    for (i = 0; i < anchors.length; i++) {
      if (anchors[i].getAttribute('rel') === rel) {
        swap(anchors[i]);
      }
    }
  }

  function onClick(event) {
    var node = event.target;
    if (supported !== true) {
      return;
    }
    while (node && node !== document) {
      if (node.nodeType === 1 && node.tagName === 'A' && node.hasAttribute('data-avif')) {
        swapGroup(node);
        return;
      }
      node = node.parentNode;
    }
  }

  function start() {
    detect(function (result) {
      supported = result;
      if (supported) {
        swapAll();
      }
    });
  }

  if (!document.querySelector || !document.addEventListener) {
    return;
  }

  // Capture phase, so the rewrite lands before the lightbox's own click handler runs.
  document.addEventListener('click', onClick, true);
  document.addEventListener('error', onError, true);

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
  } else {
    start();
  }
})();
