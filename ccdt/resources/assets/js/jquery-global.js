/**
 * Expose jQuery globally before any plugin is evaluated. Bootstrap 3's
 * plugins (bootstrap-sass) and public/js/equalheight.js expect a global
 * jQuery. ES imports run in order, so importing this module first
 * guarantees window.jQuery exists when bootstrap-sass is loaded.
 */

import jQuery from 'jquery';

window.$ = window.jQuery = jQuery;
