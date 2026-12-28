(function () {
  'use strict';
  document.body.classList.add('express-js');

  // Show times from the server in the reader's own time zone.
  document.querySelectorAll('.express-panel time[datetime]').forEach(function (time) {
    var date = new Date(time.dateTime);
    if (!isNaN(date)) time.textContent = date.toLocaleString([], {dateStyle: 'medium', timeStyle: 'short'});
  });

  var form = document.getElementById('express-review-form');
  var dirty = false;
  if (form) {
    var cards = Array.prototype.slice.call(form.querySelectorAll('.express-draft'));
    var summary = document.getElementById('express-summary');
    var words = {approve: 'to approve', 'return': 'to send back', discard: 'to discard'};
    var skipped = 0;
    var refresh = function () {
      var totals = {approve: 0, 'return': 0, discard: 0};
      cards.forEach(function (card) {
        var checked = card.querySelector('.express-decision input:checked');
        var decision = checked ? checked.value : '';
        Object.keys(totals).forEach(function (name) {
          card.classList.toggle('is-' + name, decision === name);
        });
        if (decision) totals[decision]++;
        var text = card.querySelector('textarea');
        if (text) {
          var length = Array.from(text.value).length;
          var count = card.querySelector('.express-charcount');
          var long = length > Number(text.dataset.max);
          count.textContent = length + ' characters' + (long ? ', longer than your guideline of ' + text.dataset.max : '');
          count.classList.toggle('is-long', long);
        }
      });
      form.classList.toggle('has-return', totals['return'] > 0);
      if (summary) {
        var parts = Object.keys(totals).filter(function (name) { return totals[name]; })
          .map(function (name) { return totals[name] + ' ' + words[name]; });
        summary.textContent = (parts.length ? parts.join(', ') : 'No decisions yet')
          + (skipped ? '. ' + skipped + ' without text not marked' : '');
      }
    };
    form.addEventListener('input', function () { dirty = true; skipped = 0; refresh(); });
    form.querySelectorAll('[data-mark]').forEach(function (button) {
      button.addEventListener('click', function () {
        skipped = 0;
        cards.forEach(function (card) {
          var text = card.querySelector('textarea');
          // There is nothing to approve when the AI wrote no text.
          var empty = button.dataset.mark === 'approve' && text && !text.value.trim();
          if (empty) skipped++;
          var choice = card.querySelector('.express-decision input[value="' + (empty ? '' : button.dataset.mark) + '"]');
          if (choice) choice.checked = true;
        });
        dirty = true;
        refresh();
      });
    });
    form.addEventListener('submit', function () { dirty = false; });
    window.addEventListener('beforeunload', function (event) {
      if (dirty) { event.preventDefault(); event.returnValue = ''; }
    });
    refresh();
  }

  // Ask only for the confirmation that fits the chosen decision.
  var bulk = document.getElementById('express-bulk-form');
  if (bulk) {
    var confirmFor = function () {
      var chosen = bulk.querySelector('[name="decision"]:checked');
      bulk.querySelectorAll('[data-confirm]').forEach(function (label) {
        var show = !!chosen && (label.dataset.confirm === 'approve') === (chosen.value === 'approve');
        label.classList.toggle('is-hidden', !show);
        label.querySelector('input').required = show;
      });
    };
    bulk.addEventListener('change', confirmFor);
    confirmFor();
  }

  var run = document.getElementById('express-run');
  if (run && (run.dataset.status === 'running' || run.dataset.status === 'paused')) {
    var firstReady = Number(run.dataset.ready);
    var poll = function () {
      fetch(run.dataset.url, {credentials: 'same-origin', cache: 'no-store'}).then(function (response) {
        if (!response.ok) throw new Error(response.status);
        return response.json();
      }).then(function (data) {
        run.querySelector('progress').value = data.done;
        run.querySelector('[data-field="done"]').textContent = data.done;
        run.querySelector('[data-field="failed"]').textContent = data.failed;
        run.querySelector('[data-field="tokens"]').textContent = Number(data.tokens).toLocaleString();
        run.querySelector('[data-stalled]').hidden = !data.stalled;
        if (data.status !== run.dataset.status) {
          // Never throw away decisions that are not applied yet.
          if (!dirty) { window.location.reload(); return; }
          announce('The run has changed: it is now ' + data.status + '. Apply your decisions to update this page.');
          return;
        }
        if (data.ready > firstReady) {
          announce((data.ready - firstReady) + ' new draft(s) since you opened this page. Reload to see them.');
        }
        setTimeout(poll, data.status === 'running' ? 4000 : 30000);
      }).catch(function () { setTimeout(poll, 30000); });
    };
    setTimeout(poll, run.dataset.status === 'running' ? 3000 : 30000);
  }

  function announce(text) {
    var box = document.getElementById('express-new-drafts');
    if (box && box.textContent !== text) { box.textContent = text; box.hidden = false; }
  }
}());
