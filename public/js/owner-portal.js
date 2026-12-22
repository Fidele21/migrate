/*
 * The premises owner portal's own behaviour.
 *
 * Plain JavaScript in public/, loaded with a <script src> rather than
 * built through Vite, for the same reason the portal carries its own CSS:
 * this page opens from an email, on whatever connection the owner has,
 * outside the application's authenticated shell. A build artefact that
 * failed to arrive would leave the form working but silent.
 *
 * NOTHING HERE IS A CONTROL. Every rule it appears to enforce - the
 * deadline, what may be answered, whether a submission is allowed - is
 * enforced on the server, in OwnerPortalController. This file makes the
 * form legible: it shows what has been answered, keeps a running count,
 * and estimates the mark. Switch JavaScript off and the form still
 * submits, still saves, and still scores; it simply stops telling the
 * owner where they are as they go.
 *
 * WHY IT EXISTS AT ALL. The first version of this screen had none, and
 * the Unit's report was that tapping Yes changed nothing on the page and
 * that there was no way to tell how far through you were. Both of those
 * are this file.
 */
(function () {
    'use strict';

    var form = document.getElementById('responseForm');

    if (!form) {
        return;
    }

    /* Whether anything has been typed or chosen since the page loaded,
       and whether a submit is already under way - together they decide
       the unsaved-work warning. Declared here rather than beside the
       handler that sets them: var hoists, so the handler would work
       either way, and a reader should meet them before their first use. */
    var touched = false;
    var leaving = false;

    /* ==============================================================
       Answering has to look like something
       ============================================================== */

    /*
     * The CSS selects on :has(input:checked) where that is supported, and
     * on .on where it is not. Both set the same properties, so the two can
     * never disagree about what "chosen" looks like - and this runs
     * regardless, because a browser that supports :has() still costs
     * nothing to keep the class in step with.
     */
    function paintGroup(group) {
        group.querySelectorAll('.seg-opt').forEach(function (opt) {
            var input = opt.querySelector('input');
            opt.classList.toggle('on', !!(input && input.checked));
        });
    }

    /* ==============================================================
       Where you are
       ============================================================== */

    var questions = Array.prototype.slice.call(form.querySelectorAll('[data-q]'));
    var countEl   = document.getElementById('trackCount');
    var barEl     = document.getElementById('trackBar');
    var markEl    = document.getElementById('trackMark');
    var nextBtn   = document.getElementById('nextUnanswered');
    var hintEl    = document.getElementById('actsHint');
    var gapPanel  = document.getElementById('gapPanel');
    var gapList   = document.getElementById('gapList');
    var gapCount  = document.getElementById('gapCount');

    function answerOf(question) {
        var picked = question.querySelector('input[type=radio]:checked');

        return picked ? picked.value : null;
    }

    /*
     * The same arithmetic as App\Services\OwnerSelfAssessment, and so the
     * same as Inspection::recalculate(): earned weight over possible
     * weight, counting only Yes and No, with a prohibition item complying
     * on No. An estimate that used a different sum from the server's would
     * be worse than no estimate - the figure moves as you answer and then
     * changes when the page reloads, and the owner stops trusting either.
     */
    function tally() {
        var answered = 0;
        var earned   = 0;
        var possible = 0;

        questions.forEach(function (question) {
            var value = answerOf(question);

            if (value === null) {
                question.classList.remove('is-done');

                return;
            }

            answered += 1;
            question.classList.add('is-done');

            /* The moment a gap is filled it stops being one. Leaving the
               red on a question the reader has just answered is how a
               form starts arguing with the person using it. */
            question.classList.remove('is-missing');

            if (value === 'na') {
                return;   /* counts towards neither side */
            }

            var weight = parseFloat(question.getAttribute('data-weight')) || 0;

            if (weight <= 0) {
                return;
            }

            possible += weight;

            var prohibited = question.getAttribute('data-prohibition') === '1';
            var complies   = prohibited ? value === 'no' : value === 'yes';

            if (complies) {
                earned += weight;
            }
        });

        return {
            answered: answered,
            total: questions.length,
            percentage: possible > 0 ? (100 * earned / possible) : null
        };
    }

    /* The same bands as App\Support\ComplianceBand. */
    function bandOf(percentage) {
        if (percentage >= 98) {
            return { label: 'Compliant', tone: 'good' };
        }

        if (percentage >= 50) {
            return { label: 'Improvement notice', tone: 'warn' };
        }

        return { label: 'Temporary closure', tone: 'bad' };
    }

    function render() {
        var state = tally();

        if (countEl) {
            countEl.textContent = state.answered + ' of ' + state.total;
        }

        if (barEl) {
            barEl.style.width = state.total
                ? Math.round(100 * state.answered / state.total) + '%'
                : '0%';
        }

        if (markEl) {
            if (state.percentage === null) {
                markEl.textContent = '—';
                markEl.className = 'chip flat';
            } else {
                var band = bandOf(state.percentage);

                markEl.textContent = (Math.round(state.percentage * 10) / 10) + '%';
                markEl.className = 'chip ' + band.tone;
                markEl.title = 'Your self-assessment so far: ' + band.label;
            }
        }

        /* Per-section counts, so a collapsed section still says how much
           of it is left. */
        document.querySelectorAll('[data-sec]').forEach(function (section) {
            var chip = section.querySelector('[data-sec-count]');

            if (!chip) {
                return;
            }

            var within = Array.prototype.slice.call(section.querySelectorAll('[data-q]'));
            var done   = within.filter(function (q) { return answerOf(q) !== null; }).length;

            chip.textContent = done + '/' + within.length;
            chip.className = 'chip ' + (done === within.length && within.length ? 'good' : 'flat');
        });

        var remaining = state.total - state.answered;

        /* The gap panel goes once there is nothing left for it to list. */
        if (gapPanel && !gapPanel.hidden && remaining === 0) {
            gapPanel.hidden = true;

            document.querySelectorAll('.sec.has-gap').forEach(function (section) {
                section.classList.remove('has-gap');
            });
        }

        if (nextBtn) {
            nextBtn.hidden = remaining === 0;
        }

        if (hintEl) {
            hintEl.textContent = remaining === 0
                ? 'Every requirement answered. Nothing is sent until you submit.'
                : remaining + (remaining === 1 ? ' requirement' : ' requirements')
                  + ' still to answer — every one is required.';
        }
    }

    /* ==============================================================
       Where the gaps are

       The server renders this same panel on a refused submission - see
       OwnerPortalController::submit() and portal/respond.blade.php - so
       the two have to agree. This rebuilds it from the page when the
       reader tries to submit with requirements still open, which saves
       them a round trip to be told something the page already knows.
       ============================================================== */

    function unansweredList() {
        return questions.filter(function (question) {
            return answerOf(question) === null;
        });
    }

    function showGaps(gaps) {
        if (!gapPanel) {
            return;
        }

        if (!gaps.length) {
            gapPanel.hidden = true;

            return;
        }

        if (gapCount) {
            gapCount.textContent = gaps.length;
        }

        if (gapList) {
            gapList.innerHTML = '';

            gaps.forEach(function (question) {
                var section = question.closest('[data-sec]');
                var title   = section ? section.querySelector('.sec-title') : null;
                var ask     = question.querySelector('.q-ask');

                var li = document.createElement('li');
                var a  = document.createElement('a');

                a.href = '#' + question.id;

                if (title) {
                    var where = document.createElement('span');

                    where.className = 'gaps-where';
                    where.textContent = title.textContent.trim();
                    a.appendChild(where);
                }

                /* textContent, never innerHTML: this is a requirement's
                   own wording going back onto the page, and it has come
                   from a checklist somebody typed. */
                a.appendChild(document.createTextNode(
                    ask ? ask.textContent.trim() : 'A requirement'
                ));

                li.appendChild(a);
                gapList.appendChild(li);
            });
        }

        gaps.forEach(function (question) {
            question.classList.add('is-missing');

            var section = question.closest('[data-sec]');

            if (section) {
                section.classList.add('has-gap');

                if (!section.open) {
                    section.open = true;
                }
            }
        });

        gapPanel.hidden = false;
    }

    /* ==============================================================
       Moving through it
       ============================================================== */

    function firstUnanswered() {
        for (var i = 0; i < questions.length; i++) {
            if (answerOf(questions[i]) === null) {
                return questions[i];
            }
        }

        return null;
    }

    if (nextBtn) {
        nextBtn.addEventListener('click', function () {
            var question = firstUnanswered();

            if (!question) {
                return;
            }

            /* Open the section it is in - it may well be collapsed - then
               scroll to the question rather than the section, so the
               reader lands on the thing they have to answer. */
            var section = question.closest('[data-sec]');

            if (section && !section.open) {
                section.open = true;
            }

            question.scrollIntoView({ block: 'center', behavior: 'smooth' });

            var focusable = question.querySelector('input[type=radio]');

            if (focusable) {
                focusable.focus({ preventScroll: true });
            }
        });
    }

    /* ==============================================================
       Events
       ============================================================== */

    form.addEventListener('change', function (event) {
        var target = event.target;

        if (target && target.type === 'radio') {
            var group = target.closest('.seg');

            if (group) {
                paintGroup(group);
            }
        }

        render();
        touched = true;
    });

    form.addEventListener('input', function () {
        touched = true;
    });

    /* The comment field, folded away until it is wanted. */
    form.addEventListener('click', function (event) {
        var toggle = event.target.closest('[data-note-toggle]');

        if (!toggle) {
            return;
        }

        var wrap = toggle.parentElement.querySelector('[data-note]');

        if (!wrap) {
            return;
        }

        wrap.hidden = !wrap.hidden;
        toggle.textContent = wrap.hidden ? '+ Add a comment' : 'Hide comment';

        if (!wrap.hidden) {
            var field = wrap.querySelector('input, textarea');

            if (field) {
                field.focus();
            }
        }
    });

    /* ==============================================================
       Submitting
       ============================================================== */

    form.addEventListener('submit', function (event) {
        /* event.submitter is not everywhere yet. Where it is missing the
           focused element is the button that was pressed, which is true
           for a click and for Enter on a focused button alike. */
        var button = event.submitter
            || (document.activeElement && document.activeElement.form === form
                ? document.activeElement
                : null);

        if (button && button.hasAttribute('data-submit')) {
            var gaps = unansweredList();

            /* Every requirement is mandatory. The server refuses an
               incomplete submission outright - see
               OwnerPortalController::submit() - and this stops the trip
               there and back, marks each gap and lists them with a link.
               It is a courtesy in front of the rule, never the rule
               itself: with JavaScript off the server says the same thing
               on the next page load. */
            if (gaps.length) {
                event.preventDefault();

                showGaps(gaps);

                if (gapPanel) {
                    gapPanel.scrollIntoView({ block: 'start', behavior: 'smooth' });
                }

                return;
            }

            if (!window.confirm('Submit your response to the Inspection Unit?'
                + '\n\nYou will not be able to change it afterwards.')) {
                event.preventDefault();

                return;
            }
        }

        /* Whichever button was pressed, the form is on its way - so the
           unsaved-work warning must not fire on top of it. */
        leaving = true;
    });

    window.addEventListener('beforeunload', function (event) {
        if (!touched || leaving) {
            return;
        }

        /* Every browser shows its own wording now; the string is ignored
           and only the act of setting it matters. */
        event.preventDefault();
        event.returnValue = '';
    });

    /* ==============================================================
       Start
       ============================================================== */

    form.querySelectorAll('.seg').forEach(paintGroup);
    render();
}());
