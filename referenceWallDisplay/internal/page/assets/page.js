// The wall display's one script. Every 5 seconds it asks the program for its version, giving up on an
// ask after 4 seconds, and reloads the page when the version differs from the one the page was drawn
// at. On a clock of its own, every 5 seconds whatever the asks do, it checks how long since a version
// was last answered: past 300 seconds it empties the names, so that a stopped or stalled program does
// not leave names on the wall, and says since when the page is not updated. Once the page and its
// font are drawn, the calendar's last days are hidden, one at a time, until every day shown fits
// whole in its part of the screen, so no day is shown cut short.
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

  function fit() {
    var main = document.querySelector("main");
    document.querySelectorAll(".upcomingSessions").forEach(function (section) {
      var bottom = Math.min(section.getBoundingClientRect().bottom, main.getBoundingClientRect().bottom);
      var days = Array.prototype.slice.call(section.querySelectorAll(".days"));
      function overflows() {
        return days.some(function (day) {
          return !day.hidden && day.getBoundingClientRect().bottom > bottom + 1;
        });
      }
      for (var last = days.length - 1; last > 0 && overflows(); last--) {
        days[last].hidden = true;
      }
    });
  }

  document.fonts.ready.then(fit);
  setInterval(ask, 5000);
  setInterval(clear, 5000);
})();
