/* Shared routes resolved from this file, independent of the current page URL. */
(() => {
  const root = new URL("../", document.currentScript.src);
  window.FinderPawsPaths = Object.freeze({
    api: new URL("backend/php.index.php", root).href,
    login: new URL("frontend/login.html", root).href,
    dashboard: new URL("frontend/dashboard.html", root).href
  });
})();
