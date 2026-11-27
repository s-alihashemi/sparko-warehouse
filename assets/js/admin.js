(function () {
  "use strict";

  document.addEventListener("DOMContentLoaded", function () {
    // Dynamic document line items.
    var addBtn = document.getElementById("sparko-add-line");
    var linesContainer = document.getElementById("sparko-doc-lines");
    if (addBtn && linesContainer) {
      addBtn.addEventListener("click", function () {
        var firstRow = linesContainer.querySelector(".sparko-doc-line-row");
        if (!firstRow) return;
        var clone = firstRow.cloneNode(true);
        clone.querySelectorAll("input").forEach(function (inp) {
          inp.value = inp.type === "number" ? "1" : "";
        });
        linesContainer.appendChild(clone);
      });
    }

    // Show/hide destination warehouse when doc_type === 'transfer'.
    var docTypeSelect = document.getElementById("sparko-doc-type");
    var targetWhWrap = document.getElementById("sparko-target-wh-wrap");
    if (docTypeSelect && targetWhWrap) {
      var syncTargetVisibility = function () {
        targetWhWrap.style.display = docTypeSelect.value === "transfer" ? "block" : "none";
      };
      docTypeSelect.addEventListener("change", syncTargetVisibility);
      syncTargetVisibility();
    }

    // Prevent double-submission on inventory forms.
    document.querySelectorAll("form.sparko-guard-submit").forEach(function (form) {
      form.addEventListener("submit", function () {
        var btn = form.querySelector('button[type="submit"]');
        if (btn) {
          btn.disabled = true;
          btn.dataset.origText = btn.textContent;
          btn.textContent = "Submitting...";
        }
      });
    });

    // Keyboard barcode scanner support: focus search box with '/'.
    var searchInput = document.getElementById("sparko-item-search");
    if (searchInput) {
      document.addEventListener("keydown", function (e) {
        if (e.key === "/" && document.activeElement.tagName !== "INPUT" && document.activeElement.tagName !== "TEXTAREA") {
          e.preventDefault();
          searchInput.focus();
          searchInput.select();
        }
      });
    }
  });
})();
