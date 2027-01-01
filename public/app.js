'use strict';

const $ = (selector, root = document) => root.querySelector(selector);
const $$ = (selector, root = document) => [...root.querySelectorAll(selector)];

async function api(action, data) {
  const options = data === undefined ? {} : {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(data),
  };
  let response;
  let result;
  try {
    response = await fetch(`/api.php?action=${action}`, options);
    result = await response.json();
  } catch {
    throw Object.assign(new Error('Sunucuya ulaşılamadı. Bağlantınızı kontrol edip yeniden deneyin.'), { error: 'network' });
  }
  if (!response.ok) {
    throw Object.assign(new Error(result.message), result);
  }
  return result;
}

/** Runs one request for a form: blocks double clicks and shows the error next to the button. */
async function submitting(form, work) {
  const message = $('.message', form);
  const buttons = $$('button', form).filter((button) => !button.disabled);
  message.textContent = '';
  message.classList.remove('info');
  buttons.forEach((button) => { button.disabled = true; });
  try {
    return await work();
  } catch (error) {
    message.textContent = error.message;
    return undefined;
  } finally {
    buttons.forEach((button) => { button.disabled = false; });
  }
}

/** Shows the first problem as text and moves focus to its field. */
function invalid(form, field, text) {
  $('.message', form).textContent = text;
  field.setAttribute('aria-invalid', 'true');
  field.focus();
  field.addEventListener('input', () => field.removeAttribute('aria-invalid'), { once: true });
  return false;
}

function checkEmail(form, field, text = 'Geçerli bir e-posta adresi yazın.') {
  return field.value.trim() !== '' && field.validity.valid ? true : invalid(form, field, text);
}

// ---------------------------------------------------------------- block page

function startBlockPage(form) {
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const token = new URLSearchParams(location.search).get('token') ?? '';
    if (await submitting(form, () => api('block', { token }))) {
      const done = document.createElement('h1');
      done.textContent = 'Bu adrese artık mektup gönderilmeyecek.';
      done.tabIndex = -1;
      form.replaceChildren(done);
      done.focus();
    }
  });
}

// --------------------------------------------------------------------- dates

const MONTHS = ['Ocak', 'Şubat', 'Mart', 'Nisan', 'Mayıs', 'Haziran', 'Temmuz', 'Ağustos', 'Eylül', 'Ekim', 'Kasım', 'Aralık'];

/** Today in Istanbul, shifted, as YYYY-MM-DD. */
function istanbulDate({ days = 0, years = 0 } = {}) {
  const [year, month, day] = new Intl.DateTimeFormat('en-CA', { timeZone: 'Europe/Istanbul' }).format(new Date()).split('-').map(Number);
  return new Date(Date.UTC(year + years, month - 1, day + days)).toISOString().slice(0, 10);
}

function longDate(date) {
  const [year, month, day] = date.split('-').map(Number);
  return `${day} ${MONTHS[month - 1]} ${year}`;
}

/** Writes a date into a postmark, or clears it. */
function stampDate(mark, date) {
  const [day, month, year] = date ? longDate(date).split(' ') : ['', '', ''];
  $('.mark-day', mark).textContent = date ? `${day} ${month.slice(0, 3).toLocaleUpperCase('tr-TR')}` : '';
  $('.mark-year', mark).textContent = year;
}

function limitDate(input) {
  input.min = istanbulDate({ days: 1 });
  input.max = istanbulDate({ years: 10 });
}

const validDate = (input) => input.value !== '' && input.validity.valid;
const DATE_ERROR = 'Teslim tarihi en erken yarın, en geç 10 yıl sonra olabilir.';

// ----------------------------------------------------------------- templates

const TEMPLATES = [
  ['Boş sayfa', ''],
  ['Kendime', `Sevgili ben,

Bunu yazarken neredeyim, yanımda kim var:

Bu aralar aklımı en çok kurcalayan şey:

Sen bunu okurken hâlâ yapıyor olmanı umduğum şey:

Sana sormak istediğim soru:
`],
  ['Özür', `Sevgili

Sana bir özür borcum var.

Yaptığım şey:

O gün söyleyemediğim:

Senden bir cevap beklemiyorum. Bilmeni istedim.
`],
  ['Doğum günü', `Sevgili

Doğum günün kutlu olsun.

Bunu aylar önce, sen farkında değilken yazdım. O günlerde seninle ilgili aklımda kalan şey:

Yeni yaşında senin için dilediğim:
`],
  ['Yıldönümü', `Sevgilim,

Bugün bizim günümüz.

Bu mektubu yazarken en sevdiğim anımız:

Sana yeterince söylemediğim:

Bir sonraki yıldönümümüzde birlikte yapmak istediğim:
`],
  ['Teşekkür', `Sevgili

Sana bir teşekkür borçluyum.

Benim için yaptığın şey:

O günden sonra bende değişen:

İyi ki karşıma çıktın.
`],
  ['Yeni yıl', `Merhaba,

Yeni yılın kutlu olsun.

Geride kalan yıldan saklamak istediğim an:

Bırakmak istediğim:

Bu yıl için tek bir dileğim var:
`],
  ['Çocuğuma', `Canım çocuğum,

Bunu yazdığım gün sen şu kadarcıktın:

Bu aralar en sevdiğin şey:

Senden öğrendiğim:

Büyüdüğünde bilmeni istediğim:
`],
];

// ---------------------------------------------------------------- code step

/**
 * Opens the one-time code form inside `slot`. `verify(requestId, code)` performs the operation;
 * `done(result)` runs after it succeeds. `error` is set when the first code could not be mailed.
 */
function askCode(slot, { requestId, title, intro, button, back, error = '', verify, done, onBack }) {
  slot.replaceChildren($('#code-template').content.cloneNode(true));
  const form = $('form', slot);
  const input = $('#code', form);
  const status = $('.code-status', form);
  const resend = $('[data-resend]', form);
  $('h2', form).textContent = title;
  $('.code-intro', form).textContent = intro;
  $('[type=submit]', form).textContent = button;
  $('[data-back]', form).textContent = back;
  $('.message', form).textContent = error;

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    status.textContent = '';
    const code = input.value.replace(/\s/g, '');
    if (!/^\d{6}$/.test(code)) {
      invalid(form, input, 'E-postanızdaki 6 haneli kodu yazın.');
      return;
    }
    const result = await submitting(form, () => verify(requestId, code));
    if (result) {
      slot.replaceChildren();
      done(result);
    } else {
      input.select();
    }
  });

  resend.addEventListener('click', async () => {
    status.textContent = '';
    const result = await submitting(form, async () => {
      try {
        return await api('resend', { request_id: requestId });
      } catch (failure) {
        // The old request is gone even when the new mail could not be sent.
        requestId = failure.request_id ?? requestId;
        throw failure;
      }
    });
    if (result) {
      requestId = result.request_id;
      input.value = '';
      status.textContent = 'Yeni kod gönderildi. Önceki kod artık geçersiz.';
      input.focus();
    }
  });

  $('[data-back]', form).addEventListener('click', () => {
    slot.replaceChildren();
    onBack();
  });

  slot.scrollIntoView({ block: 'nearest' });
  input.focus();
}

/** A code request whose mail failed still has an id, so the visitor can ask again. */
async function requestCode(work) {
  try {
    return { id: (await work()).request_id, error: '' };
  } catch (failure) {
    if (failure.request_id) {
      return { id: failure.request_id, error: failure.message };
    }
    throw failure;
  }
}

function confirmAction(title, text, yes) {
  const dialog = $('#confirm');
  $('#confirm-title').textContent = title;
  $('#confirm-text').textContent = text;
  $('#confirm-yes').textContent = yes;
  dialog.returnValue = 'no';
  dialog.showModal();
  return new Promise((resolve) => {
    dialog.addEventListener('close', () => resolve(dialog.returnValue === 'yes'), { once: true });
  });
}

// -------------------------------------------------------------- writing view

function startWriting() {
  const form = $('#write-form');
  const fields = $('#write-fields');
  const body = $('#body');
  const template = $('#template');
  const date = $('#date');
  const slot = $('#seal-code');
  let templateIndex = 0;

  TEMPLATES.forEach(([name], index) => template.add(new Option(name, index)));

  const choice = (name) => form.elements[name].value;
  const length = () => [...body.value].length;
  const untouched = () => body.value.trim() === '' || body.value === TEMPLATES[templateIndex][1];
  const deliverOn = () => (choice('when') === 'custom' ? date.value : istanbulDate({ years: Number(choice('when')) }));

  function showCount() {
    $('#counter').textContent = `${length().toLocaleString('tr-TR')} / 20.000`;
    $('#counter').classList.toggle('over', length() > 20000);
  }

  function showDate() {
    limitDate(date);
    const custom = choice('when') === 'custom';
    $('#custom-date').hidden = !custom;
    const known = !custom || validDate(date);
    stampDate($('#postmark'), known ? deliverOn() : '');
    $('#when-text').textContent = known ? `${longDate(deliverOn())} günü, sabah 9’dan sonra yola çıkar.` : '';
  }

  function showRecipient() {
    $('#recipient-field').hidden = choice('to') !== 'other';
  }

  function reset() {
    form.reset();
    templateIndex = 0;
    fields.disabled = false;
    $('.message', form).textContent = '';
    showCount();
    showDate();
    showRecipient();
  }

  template.addEventListener('change', async () => {
    const next = Number(template.value);
    if (!untouched() && !await confirmAction('Yazdıklarınız silinsin mi?', 'Şablon, sayfadaki metnin yerine geçer.', 'Metni sil, şablonu koy')) {
      template.value = String(templateIndex);
      return;
    }
    templateIndex = next;
    body.value = TEMPLATES[next][1];
    showCount();
    body.focus();
    const firstLine = body.value.indexOf('\n');
    body.setSelectionRange(Math.max(firstLine, 0), Math.max(firstLine, 0));
  });

  body.addEventListener('input', showCount);
  form.addEventListener('change', () => { showDate(); showRecipient(); });

  window.addEventListener('beforeunload', (event) => {
    if (!untouched()) {
      event.preventDefault();
    }
  });

  function check() {
    if (body.value.trim() === '') {
      return invalid(form, body, 'Mektup boş olamaz.');
    }
    if (length() > 20000) {
      return invalid(form, body, 'Mektup en fazla 20.000 karakter olabilir.');
    }
    if (choice('when') === 'custom' && !validDate(date)) {
      return invalid(form, date, DATE_ERROR);
    }
    if (choice('to') === 'other' && !checkEmail(form, $('#recipient'), 'Alıcının e-posta adresini yazın.')) {
      return false;
    }
    return checkEmail(form, $('#sender'));
  }

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    showDate();
    if (!check()) {
      return;
    }
    const toSelf = choice('to') === 'self';
    const sender = $('#sender').value.trim();
    const request = await submitting(form, () => requestCode(() => api('create', {
      body: body.value,
      deliver_on: deliverOn(),
      to_self: toSelf,
      recipient_email: toSelf ? '' : $('#recipient').value.trim(),
      sender_email: sender,
    })));
    if (!request) {
      return;
    }
    // The stored letter is what gets sealed, so the form must not change until this step ends.
    fields.disabled = true;
    askCode(slot, {
      requestId: request.id,
      error: request.error,
      title: 'Son adım: kodu girin',
      intro: `${sender} adresine bir kod gönderdik. Kod 10 dakika geçerli.`,
      button: 'Mektubu mühürle',
      back: 'Mektuba dön ve düzenle',
      verify: (id, code) => api('seal', { request_id: id, code }),
      done(result) {
        const mark = $('#postmark').cloneNode(true);
        mark.removeAttribute('id');
        mark.classList.add('stamped');
        $('#done-stamp').replaceChildren(mark);
        $('#done-date').textContent = longDate(result.deliver_on);
        $('#done-id').textContent = result.id;
        reset();
        showView('done');
      },
      onBack() {
        fields.disabled = false;
        body.focus();
      },
    });
  });

  $('#write-again').addEventListener('click', () => showView('write'));
  reset();
}

// -------------------------------------------------------------- letters view

const STATUS = { sealed: 'Mühürlü', sending: 'Gönderiliyor', sent: 'Gönderildi', failed: 'Gönderilemedi' };

function signedOut(message = '') {
  $('#account').hidden = true;
  $('#letters-aside').hidden = false;
  $('#letter-list').replaceChildren();
  $('#change-code').replaceChildren();
  $('#change-form').hidden = false;
  $('#change-form').reset();
  $('#change-panel').open = false;
  $('#login-form').hidden = $('#login-code').childElementCount > 0;
  $('#login-form .message').textContent = message;
}

/** Returns false when there is no session. Other errors are shown above the list. */
async function loadLetters(quiet = false) {
  try {
    const { email, letters } = await api('letters');
    $('#login-form').hidden = true;
    $('#login-code').replaceChildren();
    $('#account').hidden = false;
    $('#letters-aside').hidden = true;
    $('#account-email').textContent = email;
    $('#letter-list').replaceChildren(...letters.map(letterItem));
    $('#list-message').textContent = '';
    $('#list-status').textContent = letters.length ? '' : 'Bu adresten yazılmış mektup yok. İlk mektubunuzu “Mektup yaz” bölümünden yazabilirsiniz.';
    return true;
  } catch (error) {
    if (error.error === 'signed_out') {
      signedOut(quiet ? '' : error.message);
      return false;
    }
    ($('#account').hidden ? $('#login-form .message') : $('#list-message')).textContent = error.message;
    return false;
  }
}

/** Performs a change on a letter, then refreshes the list. */
async function changeLetter(action, data, success) {
  try {
    await api(action, data);
  } catch (error) {
    if (error.error === 'signed_out') {
      signedOut(error.message);
    } else {
      $('#list-message').textContent = error.message;
    }
    return;
  }
  if (await loadLetters()) {
    $('#list-status').textContent = success;
    $('#letters-title').focus();
  }
}

function letterItem(letter) {
  const item = $('#letter-template').content.cloneNode(true).firstElementChild;
  const edit = $('[data-edit]', item);
  const cancel = $('[data-cancel]', item);
  const form = $('.edit-form', item);
  const input = $('input', form);
  const date = longDate(letter.deliver_on);

  $('.letter-date', item).textContent = date;
  $('.letter-to', item).textContent = letter.recipient;
  $('.letter-status', item).textContent = STATUS[letter.status];
  $('.letter-status', item).classList.add(letter.status);
  $('.letter-id', item).textContent = letter.id;

  edit.hidden = !['sealed', 'failed'].includes(letter.status);
  cancel.hidden = letter.status !== 'sealed';
  edit.textContent = letter.status === 'failed' ? 'Yeni tarih ver' : 'Tarihi değiştir';
  edit.setAttribute('aria-label', `${edit.textContent}: ${letter.id}`);
  cancel.setAttribute('aria-label', `İptal et: ${letter.id}`);

  edit.addEventListener('click', () => {
    form.hidden = !form.hidden;
    edit.setAttribute('aria-expanded', String(!form.hidden));
    if (!form.hidden) {
      limitDate(input);
      input.value = letter.deliver_on >= input.min ? letter.deliver_on : '';
      input.focus();
    }
  });

  form.addEventListener('submit', (event) => {
    event.preventDefault();
    if (!validDate(input)) {
      $('#list-message').textContent = DATE_ERROR;
      input.focus();
      return;
    }
    changeLetter('reschedule', { id: letter.id, deliver_on: input.value }, `Teslim tarihi ${longDate(input.value)} oldu.`);
  });

  cancel.addEventListener('click', async () => {
    if (await confirmAction('Mektup iptal edilsin mi?', `${letter.recipient} adresine ${date} günü gidecek mektup kalıcı olarak silinir. Geri alınamaz.`, 'Mektubu sil')) {
      changeLetter('cancel', { id: letter.id }, 'Mektup iptal edildi ve silindi.');
    }
  });
  return item;
}

function startLetters() {
  const login = $('#login-form');
  const change = $('#change-form');

  login.addEventListener('submit', async (event) => {
    event.preventDefault();
    const field = $('#login-email');
    if (!checkEmail(login, field)) {
      return;
    }
    const email = field.value.trim();
    const request = await submitting(login, () => requestCode(() => api('login', { email })));
    if (!request) {
      return;
    }
    login.hidden = true;
    askCode($('#login-code'), {
      requestId: request.id,
      error: request.error,
      title: 'Giriş kodunu girin',
      intro: `${email} adresine bir kod gönderdik. Kod 10 dakika geçerli.`,
      button: 'Giriş yap',
      back: 'Başka adres yaz',
      verify: (id, code) => api('login_verify', { request_id: id, code }),
      done: async () => {
        await loadLetters();
        $('#letters-title').focus();
      },
      onBack() {
        login.hidden = false;
        field.focus();
      },
    });
  });

  $('#logout').addEventListener('click', async () => {
    try {
      await api('logout', {});
      signedOut();
      $('#letters-title').focus();
    } catch (error) {
      $('#list-message').textContent = error.message;
    }
  });

  /** A lost session ends the change; everything else stays in the code form. */
  const guarded = (work) => async (...args) => {
    try {
      return await work(...args);
    } catch (error) {
      if (error.error === 'signed_out') {
        signedOut(error.message);
      }
      throw error;
    }
  };
  const changeBack = () => {
    change.hidden = false;
    $('#new-email').focus();
  };

  change.addEventListener('submit', async (event) => {
    event.preventDefault();
    const field = $('#new-email');
    if (!checkEmail(change, field)) {
      return;
    }
    const newEmail = field.value.trim();
    const request = await submitting(change, () => requestCode(guarded(() => api('change_start', { new_email: newEmail }))));
    if (!request) {
      return;
    }
    change.hidden = true;
    const slot = $('#change-code');
    askCode(slot, {
      requestId: request.id,
      error: request.error,
      title: 'Önce şu anki adresiniz',
      intro: `${$('#account-email').textContent} adresine gelen kodu girin.`,
      button: 'Değişikliği onayla',
      back: 'Vazgeç',
      verify: guarded((id, code) => requestCode(() => api('change_approve', { request_id: id, code }))),
      onBack: changeBack,
      done(next) {
        askCode(slot, {
          requestId: next.id,
          error: next.error,
          title: 'Şimdi yeni adresiniz',
          intro: `${newEmail} adresine gelen kodu girin.`,
          button: 'Adresi değiştir',
          back: 'Vazgeç',
          verify: guarded((id, code) => api('change_verify', { request_id: id, code })),
          onBack: changeBack,
          done() {
            signedOut();
            $('#login-email').value = newEmail;
            $('#letters-title').focus();
            $('#login-form .message').classList.add('info');
            $('#login-form .message').textContent = 'Adresiniz değişti. Yeni adresinizle giriş yapın.';
          },
        });
      },
    });
  });
}

// --------------------------------------------------------------------- views

const VIEW_HASHES = { home: '#anasayfa', write: '#yaz', done: '#yaz', letters: '#mektuplarim' };
let currentView = '';

function showView(name) {
  if (name === currentView) {
    return;
  }
  const first = currentView === '';
  currentView = name;
  for (const view of Object.keys(VIEW_HASHES)) {
    $(`#${view}-view`).hidden = view !== name;
  }
  $$('[data-nav]').forEach((link) => {
    if (link.dataset.nav === name) {
      link.setAttribute('aria-current', 'page');
    } else {
      link.removeAttribute('aria-current');
    }
  });
  if (!first) {
    window.scrollTo(0, 0);
    $(`#${name}-title`).focus({ preventScroll: true });
  }
  if (name === 'letters' && $('#account').hidden && $('#login-code').childElementCount === 0) {
    loadLetters(true);
  }
}

/** Every hash that is not a view of its own, such as #sorular, is a place on the home page. */
function followHash() {
  const view = { '#yaz': 'write', '#mektuplarim': 'letters' }[location.hash] ?? 'home';
  showView(view);
  if (location.hash === '#anasayfa') {
    window.scrollTo(0, 0);
  } else if (view === 'home' && location.hash) {
    document.getElementById(location.hash.slice(1))?.scrollIntoView();
  }
}

/** Opens the writing view with a template; text that is already there is only replaced after asking. */
function startFromTemplate(event) {
  openWriting(event);
  const template = $('#template');
  template.value = event.currentTarget.dataset.template;
  template.dispatchEvent(new Event('change', { bubbles: true }));
}

function openWriting(event) {
  event.preventDefault();
  history.pushState(null, '', '#yaz');
  showView('write');
}

/** The date chosen next to the sample letter moves its postmark and carries over to the form. */
function startHome() {
  $('.closing-mark').append($('.scene .postmark').cloneNode(true));
  const choices = $$('[name=hero-when]');
  const date = $('#hero-date');
  const chosen = () => choices.find((choice) => choice.checked).value;
  const show = () => {
    const custom = chosen() === 'custom';
    limitDate(date);
    $('#hero-custom').hidden = !custom;
    if (!custom || validDate(date)) {
      stampDate($('.scene .postmark'), custom ? date.value : istanbulDate({ years: Number(chosen()) }));
    }
  };
  choices.forEach((choice) => choice.addEventListener('change', show));
  date.addEventListener('input', show);
  show();
  $('[data-start]').addEventListener('click', (event) => {
    openWriting(event);
    const when = $(`#write-form [name=when][value="${chosen()}"]`);
    when.checked = true;
    if (chosen() === 'custom') {
      $('#date').value = date.value;
    }
    when.dispatchEvent(new Event('change', { bubbles: true }));
  });
}

async function showConfig() {
  let config;
  try {
    config = await api('config');
  } catch {
    return;
  }
  const fill = (selector, text) => $$(selector).forEach((element) => { element.textContent = text; });
  document.title = `${config.app_name} - Zamanda Yolculuk!`;
  fill('[data-controller-name]', config.controller_name);
  fill('[data-controller-email]', config.controller_email);
  fill('[data-backup-keep]', config.backup_keep);
  if (config.source_url) {
    $('#source-link').href = config.source_url;
    $('#source-link').hidden = false;
  }
}

if ($('#block-form')) {
  startBlockPage($('#block-form'));
} else {
  startHome();
  startWriting();
  startLetters();
  $$('[data-open-privacy]').forEach((button) => button.addEventListener('click', () => $('#privacy').showModal()));
  $$('[data-template]').forEach((link) => link.addEventListener('click', startFromTemplate));
  window.addEventListener('hashchange', followHash);
  // The same link clicked twice fires no hashchange, e.g. "Mektup yaz" after sealing.
  $$('a[href^="#"]:not([data-template]):not([data-start])').forEach((link) => link.addEventListener('click', () => { if (link.hash === location.hash) followHash(); }));
  followHash();
  showConfig();
}
