// The wall display's one script. Every 5 seconds it asks the program for its version, giving up on an
// ask after 4 seconds, and reloads the page when the version differs from the one the page was drawn
// at. On a clock of its own, every 5 seconds whatever the asks do, it checks how long since a version
// was last answered: past 300 seconds it empties the names, so that a stopped or stalled program does
// not leave names on the wall, and says since when the page is not updated.
(function () {
  "use strict";
  var drawnAt = document.body.getAttribute("data-version");
  var drawn = document.body.getAttribute("data-drawn");
  var answered = performance.now();
  var cleared = false;

  function clear() {
    if (cleared || performance.now() - answered < 300000) {
      return;
    }
    cleared = true;
    document.querySelectorAll("[data-names]").forEach(function (element) {
      element.textContent = "";
    });
    document.querySelectorAll("[data-stale]").forEach(function (element) {
      element.textContent = "Not updated since " + drawn;
    });
  }

  function ask() {
    fetch("/version", { cache: "no-store", signal: AbortSignal.timeout(4000) })
      .then(function (response) {
        if (!response.ok) {
          throw new Error("no version");
        }
        return response.text();
      })
      .then(function (version) {
        answered = performance.now();
        if (version !== drawnAt) {
          location.reload();
        }
      })
      .catch(function () {});
  }

  setInterval(ask, 5000);
  setInterval(clear, 5000);
})();
