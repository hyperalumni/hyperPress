/**
 * Points NextGEN lightbox anchors at their AVIF sidecar when the browser can decode AVIF.
 *
 * The theme emits `data-avif="<url>"` on an anchor only when a fresh `.avif` sidecar exists.
 * SimpleLightbox keeps the anchor elements and reads `href` each time it opens or navigates,
 * so rewriting `href` early (on load) and again right before a click covers every timing.
 * Nothing is rewritten until AVIF support is confirmed; the JPEG stays the fallback.
 */
(function () {
  'use strict';

  var JPEG_ATTR = 'data-jpeg-href';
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
      if (src && /\.avif$/i.test(src.split('#')[0].split('?')[0])) {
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

  function swap(anchor) {
    var avif = anchor.getAttribute('data-avif');
    var original;
    if (!avif) {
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

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
  } else {
    start();
  }
})();
