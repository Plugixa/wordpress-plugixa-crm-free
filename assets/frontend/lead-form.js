/**
 * Plugixa CRM — web-to-lead form.
 *
 * AN ENHANCEMENT, NOT THE MECHANISM. The form is a real `<form method="post" action="…">` that works
 * with this file absent or blocked; all this does is submit it without a page reload and put the
 * answer where the visitor is already looking. Everything it needs is in the markup, so there is no
 * configuration object, no inline script, and nothing to keep in step with the server.
 *
 * No build step and no dependencies on purpose: it is a few hundred lines short of anything a bundler
 * would earn its place on, and what ships is what you read.
 */
(function () {
  'use strict';

  /** Fields the server refuses regardless, so there is no point sending them. */
  var SKIP = ['submit'];

  function serialise(form) {
    var data = {};

    Array.prototype.forEach.call(form.elements, function (el) {
      if (!el.name || SKIP.indexOf(el.type) !== -1 || el.disabled) return;

      data[el.name] = el.value;
    });

    return data;
  }

  function message(form, text, kind) {
    var box = form.querySelector('.plugixa-crm-form__message');

    if (!box) return;

    box.textContent = text;
    box.className = 'plugixa-crm-form__message plugixa-crm-form__message--' + kind;
  }

  /** Mark the fields the server named, so the visitor is told which box to fix. */
  function markInvalid(form, fields) {
    form.querySelectorAll('[aria-invalid="true"]').forEach(function (el) {
      el.removeAttribute('aria-invalid');
    });

    if (!Array.isArray(fields)) return;

    fields.forEach(function (name) {
      var el = form.elements[name];

      if (el) el.setAttribute('aria-invalid', 'true');
    });

    // Focus the first one. A message at the bottom of a long form is a message nobody sees.
    var first = fields.length ? form.elements[fields[0]] : null;

    if (first && typeof first.focus === 'function') first.focus();
  }

  function submit(form) {
    var button = form.querySelector('.plugixa-crm-form__submit');
    var busy = form.getAttribute('data-busy') === '1';

    // A double-click would create two leads. The server cannot tell them apart — they are two
    // genuinely identical submissions — so the guard belongs here.
    if (busy) return;

    form.setAttribute('data-busy', '1');
    if (button) button.disabled = true;

    message(form, '', 'pending');

    fetch(form.action, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify(serialise(form)),
    })
      .then(function (response) {
        return response.json().then(function (body) {
          return { ok: response.ok, body: body };
        });
      })
      .then(function (result) {
        if (!result.ok) {
          var data = result.body || {};

          message(form, data.message || 'Sorry, that could not be sent.', 'error');
          markInvalid(form, (data.data && data.data.fields) || []);

          return;
        }

        var payload = (result.body && result.body.data) || {};

        if (payload.redirect_url) {
          window.location.assign(payload.redirect_url);

          return;
        }

        // Replace the form with its own success message: leaving a filled-in form on screen next to
        // "thanks, we got that" invites a second submission.
        var wrapper = form.parentNode;

        var notice = document.createElement('div');
        notice.className = 'plugixa-crm-form__notice plugixa-crm-form__notice--success';
        notice.setAttribute('role', 'status');
        notice.textContent = payload.message || 'Thank you.';

        wrapper.replaceChild(notice, form);
      })
      .catch(function () {
        message(form, 'Sorry, that could not be sent. Please try again.', 'error');
      })
      .then(function () {
        form.removeAttribute('data-busy');
        if (button) button.disabled = false;
      });
  }

  document.addEventListener('submit', function (event) {
    var form = event.target;

    if (!form || !form.classList || !form.classList.contains('plugixa-crm-form__form')) return;

    // Only take over once we know we can: if fetch is missing, let the browser post the form the
    // ordinary way rather than preventing the default and doing nothing.
    if (typeof window.fetch !== 'function') return;

    event.preventDefault();
    submit(form);
  });
})();
