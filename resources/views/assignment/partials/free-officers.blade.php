{{--
  Who is free on the dates chosen.

  An officer may hold only one assignment of a category over a period,
  and an officer who does the visit themselves may hold only one
  activity at all - the two rules AssignmentController::assertNoClashes()
  refuses the form by. Finding that out at the bottom of a filled-in
  form is no use to the person giving out the work: what they want to
  see, the moment they pick a day, is who is actually free on it.

  So the list sets aside whoever is already spoken for, and says how
  many were set aside and what they are doing - shown, not deleted, a
  click away, because "why is Mukamana not on the list" deserves an
  answer on the page.

  Expects $diary from the controller. Where officers are already on the
  assignment - the edit form - $keepChosen leaves them in place and
  merely says what else they have on: taking somebody off a list is not
  the same as taking them off the work, and a box silently unticked is a
  member silently dropped on save.

  The form still proves nothing: store() and update() check the same two
  rules themselves.
--}}
<script>
(function () {
  var grid = document.getElementById('who-grid');
  var note = document.getElementById('who-busy');

  if (!grid || !note) return;

  var DIARY   = @json($diary);
  var FIXED   = @json($fixedType ?? null);
  var KEEP    = @json($keepChosen ?? false);
  var startOn = document.getElementById('starts_on');
  var dueOn   = document.getElementById('due_on');
  var single  = document.getElementById('single_day');
  var typeSel = document.querySelector('select[name="type_code"]');
  var showing = false;

  function period() {
    var from = startOn && startOn.value;

    if (!from) return null;

    var to = (single && single.checked) || !dueOn || !dueOn.value ? from : dueOn.value;

    return to < from ? { from: to, to: from } : { from: from, to: to };
  }

  function currentType() {
    return typeSel ? typeSel.value : FIXED;
  }

  /* The same two rules, asked of one officer: a window of the category
     being given out bars anybody, and any window at all bars an officer
     who does the visit themselves. */
  function clashes(entry, when, type) {
    var hit = null;

    (entry.busy || []).forEach(function (w) {
      if (hit || w.from > when.to || w.to < when.from) return;
      if (entry.oneActivity || (type && w.type === type)) hit = w;
    });

    return hit;
  }

  function apply() {
    var when = period();
    var type = currentType();
    var busy = [];

    Array.prototype.forEach.call(grid.querySelectorAll('[data-officer]'), function (label) {
      var entry = DIARY[label.dataset.officer];
      var why   = label.querySelector('.who-why');
      var box   = label.querySelector('input[type=checkbox]');
      var hit   = when && entry ? clashes(entry, when, type) : null;

      /* Already on this assignment: say what else they have on, but
         leave them where they are. */
      var keep = KEEP && box && box.defaultChecked;

      label.classList.toggle('busy', !!hit && !keep);

      if (why) why.textContent = hit ? hit.label : '';

      if (box && !keep) {
        box.disabled = !!hit;
        if (hit) {
          box.checked = false;
          label.classList.remove('selected');
        }
      }

      if (hit && !keep) busy.push(label);
    });

    render(busy.length);
  }

  function render(count) {
    grid.classList.toggle('show-busy', showing);
    note.innerHTML = '';

    if (!count) return;

    var free = grid.querySelectorAll('[data-officer]').length - count;

    note.appendChild(document.createTextNode(
      free
        ? count + (count === 1 ? ' officer is' : ' officers are') + ' already working on these dates and ' +
          (count === 1 ? 'has' : 'have') + ' been set aside. '
        : 'Everybody in this list is already working on these dates. '
    ));

    var toggle = document.createElement('a');
    toggle.href = '#';
    toggle.textContent = showing ? 'Hide them' : 'Show who';
    toggle.addEventListener('click', function (e) {
      e.preventDefault();
      showing = !showing;
      apply();
    });

    note.appendChild(toggle);
  }

  [startOn, dueOn, single, typeSel].forEach(function (el) {
    if (el) el.addEventListener('change', apply);
  });

  apply();
})();
</script>
