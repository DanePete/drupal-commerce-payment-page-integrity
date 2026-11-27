/**
 * @file
 * A stand-in for a script nobody authorized, such as an injected skimmer.
 */

window.cppiUnauthorizedRan = true;
document.documentElement.dataset.cppiUnauthorized = 'ran';
