<?php
declare(strict_types=1);

/**
 * Скрипт страниц. Лежит в <head>: обработчики сидят на document и ставятся до разбора списка, поэтому нажатия
 * перехватываются с первой миллисекунды. Элементы ищутся в момент нажатия, не при загрузке. Без библиотек и внешних ресурсов.
 */
final class WebJs
{
    public const JS = <<<'JS'
(function () {
  var pending = 0, bulk = null, pollTimer = null;
  function byId(i) { return document.getElementById(i); }
  function say(msg) {
    var b = byId('err');
    if (!b) { alert('Не сохранилось: ' + msg); return; }
    var d = document.createElement('div');
    d.textContent = 'Не сохранилось: ' + msg;
    b.insertBefore(d, b.lastChild);
    b.hidden = false;
  }
  function boxOf(f) { return f.closest('.card') || f.closest('tr'); }
  function plural(n, a, b, c) { var m = n % 100, k = n % 10; return (m > 10 && m < 20) ? c : k === 1 ? a : (k > 1 && k < 5) ? b : c; }
  function post(url, data) {
    var ctl = window.AbortController ? new AbortController() : null, t = ctl && setTimeout(function () { ctl.abort(); }, 15000);
    return fetch(url, { method: 'POST', body: data, credentials: 'same-origin', headers: { 'Accept': 'application/json' }, signal: ctl ? ctl.signal : undefined })
      .then(function (r) {
        return r.json().then(function (j) { j = j || {}; return { ok: r.ok && j.ok === true, error: j.error, status: r.status, json: j }; }, function () { return { ok: false, status: r.status }; });
      })
      .catch(function (e) { return { ok: false, error: e && e.name === 'AbortError' ? 'нет ответа 15 с' : 'нет связи с сервером' }; })
      .then(function (res) { clearTimeout(t); return res; });
  }
  function why(res) { return res.error ? res.error : 'ответ сервера ' + (res.status || 'пустой'); }
  function counter(d) { var c = byId('manual-count'); if (c) { c.textContent = Math.max(0, +c.textContent + d); } }

  /* состояние строки: group — hidden/normal, feed|rule — on/off, desc — idle/loading */
  function read(f) {
    var k = f.dataset.kind;
    return k === 'group' ? (f.elements.state.value === 'normal' ? 'hidden' : 'normal') : k === 'desc' ? (f.querySelector('button').disabled ? 'loading' : 'idle') : (f.elements.to.value === '0' ? 'on' : 'off');
  }
  function render(f, v) {
    var b = f.querySelector('button'), box = boxOf(f), k = f.dataset.kind;
    if (k === 'group') {
      f.elements.state.value = v === 'hidden' ? 'normal' : 'hidden';
      b.textContent = v === 'hidden' ? 'вернуть' : 'скрыть';
      box.classList.toggle('dim', v === 'hidden');
      box.dataset.state = v;
    } else if (k === 'desc') {
      b.disabled = v === 'loading';
      b.textContent = v === 'loading' ? 'загружается…' : 'подтянуть описание';
      box.dataset.desc = v;
    } else {
      f.elements.to.value = v === 'on' ? '0' : '1';
      b.textContent = v === 'on' ? 'вкл' : 'выкл';
      b.className = v;
      b.title = v === 'on' ? 'выключить' : 'включить';
      box.classList.toggle('dim', v !== 'on');
    }
  }
  function label(f) {
    var box = boxOf(f), k = f.dataset.kind;
    var el = (k === 'group' || k === 'desc') ? box.querySelector('.title') : box.cells[k === 'feed' ? 1 : 0];
    return '«' + (el ? el.textContent.trim().slice(0, 80) : '?') + '»';
  }

  document.addEventListener('submit', function (ev) {
    var f = ev.target;
    if (!f.classList || !f.classList.contains('act') || !window.fetch || !window.URLSearchParams || !window.FormData) { return; }
    ev.preventDefault();
    var box = boxOf(f), k = f.dataset.kind, cur = read(f);
    var data = new URLSearchParams(new FormData(f));
    var target = k === 'desc' ? 'loading' : cur === 'hidden' ? 'normal' : cur === 'normal' ? 'hidden' : cur === 'on' ? 'off' : 'on';
    if (k === 'desc' && cur === 'loading') { return; }
    if (!f._pend) { f._conf = cur; }
    f._pend = (f._pend || 0) + 1;
    pending++;
    box.classList.remove('failed');
    render(f, target);
    if (k === 'desc') { box.dataset.req = '1'; box._until = Date.now() + (+document.documentElement.dataset.retry || 300) * 1000; }
    f._q = (f._q || Promise.resolve()).then(function () { return post(f.getAttribute('action'), data); }).then(function (res) {
      f._pend--;
      pending--;
      if (res.ok) {
        if (k === 'group' && f._conf !== target) { counter(target === 'hidden' ? 1 : -1); }
        f._conf = target;
        if (k === 'desc') { poll(); }
      } else {
        say(label(f) + ' — ' + why(res) + '. Строка возвращена в прежний вид.');
        box.classList.add('failed');
        if (!f._pend) { render(f, f._conf); }
      }
    });
  });

  /* «скрыть всё» — по карточкам на экране; группы с запросом описания не трогаем (запрос и есть отметка) */
  function groupForm(c) { return c.querySelector('form[data-kind=group]'); }
  function items(cards) {
    return cards.map(function (c) { var e = groupForm(c).elements; return [e.ek.value, e.tk.value, e.e.value, e.t.value]; });
  }
  function setBulkLine(html) {
    var l = byId('bulk');
    if (!l) { return; }
    l.hidden = !html;
    l.innerHTML = '';
    if (html) {
      l.appendChild(document.createTextNode(html.text));
      if (html.undo) { var a = document.createElement('a'); a.href = '#'; a.dataset.act = 'undo-bulk'; a.textContent = 'вернуть'; l.appendChild(a); }
    }
  }
  function applyBulk(cards, target) {
    cards.forEach(function (c) { var f = groupForm(c); render(f, target); f._conf = target; });
  }
  function bulkSend(cards, target, onFail) {
    var data = new URLSearchParams();
    data.set('state', target);
    data.set('payload', JSON.stringify(items(cards)));
    pending++;
    return post('group-state-bulk', data).then(function (res) {
      pending--;
      if (res.ok) { counter(target === 'hidden' ? cards.length : -cards.length); }
      else { applyBulk(cards, target === 'hidden' ? 'normal' : 'hidden'); say('массовое действие — ' + why(res) + '. Строки возвращены в прежний вид.'); onFail(); }
    });
  }
  function hideAll(btn) {
    var all = [].slice.call(document.querySelectorAll('.card')).filter(function (c) { return c.dataset.state === 'normal'; });
    var cards = all.filter(function (c) { return c.dataset.req !== '1' && !groupForm(c)._pend; });
    var kept = all.length - cards.length, more = +btn.dataset.more || 0;
    if (!cards.length) { alert('Нечего скрывать: на экране нет обычных групп без запроса описания.'); return; }
    var q = 'Скрыть ' + cards.length + ' ' + plural(cards.length, 'группу', 'группы', 'групп') + '?';
    if (kept) { q += '\n' + kept + ' с запрошенным описанием или в работе останутся.'; }
    if (more) { q += '\nЕщё ' + more + ' ' + plural(more, 'группа', 'группы', 'групп') + ' за пределами показанных не затронуты.'; }
    if (!confirm(q)) { return; }
    applyBulk(cards, 'hidden');
    bulk = cards;
    setBulkLine({ text: 'скрыто ' + cards.length + ', ', undo: true });
    bulkSend(cards, 'hidden', function () { bulk = null; setBulkLine(null); });
  }
  function undoBulk() {
    var cards = bulk;
    if (!cards) { return; }
    bulk = null;
    applyBulk(cards, 'normal');
    setBulkLine({ text: 'возвращено ' + cards.length });
    bulkSend(cards, 'normal', function () { setBulkLine({ text: 'не вернулось ' + cards.length }); });
  }

  document.addEventListener('click', function (ev) {
    var t = ev.target.closest ? ev.target.closest('[data-act]') : null;
    if (!t) { return; }
    var a = t.dataset.act;
    if (a === 'hide-all') { ev.preventDefault(); hideAll(t); }
    else if (a === 'undo-bulk') { ev.preventDefault(); undoBulk(); }
    else if (a === 'close-err') { var b = byId('err'); while (b.firstChild !== b.lastChild) { b.removeChild(b.firstChild); } b.hidden = true; }
    else if (a === 'more') {
      var d = t.previousElementSibling, open = d.classList.toggle('clip') === false;
      t.textContent = open ? 'свернуть' : 'показать целиком';
    }
  });

  /* описания: пока есть «загружается», раз в 4 с спрашиваем сервер; у карточки без ответа за срок снова кнопка */
  function isLong(s) { return s.length > 1200 || (s.match(/\n/g) || []).length >= 15; }
  function showDesc(card, text) {
    var box = card.querySelector('.descbox'), d = document.createElement('details'), s = document.createElement('summary'), x = document.createElement('div');
    d.className = 'desc'; d.open = document.documentElement.dataset.desc === '1';
    s.textContent = 'описание';
    x.className = 'dtext' + (isLong(text) ? ' clip' : '');
    x.textContent = text;
    d.appendChild(s); d.appendChild(x);
    if (isLong(text)) { var b = document.createElement('button'); b.type = 'button'; b.dataset.act = 'more'; b.textContent = 'показать целиком'; d.appendChild(b); }
    box.appendChild(d);
    var f = card.querySelector('form[data-kind=desc]');
    if (f) { f.remove(); }
    card.dataset.desc = 'ready';
    card.dataset.req = '1';
  }
  function poll() {
    clearTimeout(pollTimer);
    var cards = [].slice.call(document.querySelectorAll('.card[data-desc=loading]'));
    cards.forEach(function (c) {
      if (c._until === undefined) { c._until = Date.now() + (+c.dataset.left || 0) * 1000; }
      if (Date.now() > c._until) { var f = c.querySelector('form[data-kind=desc]'); if (f) { render(f, 'idle'); } }
    });
    cards = cards.filter(function (c) { return c.dataset.desc === 'loading'; });
    if (!cards.length) { return; }
    var data = new URLSearchParams();
    data.set('payload', JSON.stringify(cards.map(function (c) { var e = groupForm(c).elements; return [e.ek.value, e.tk.value]; })));
    post('desc-poll', data).then(function (res) {
      if (res.ok && res.json.ready) { Object.keys(res.json.ready).forEach(function (i) { showDesc(cards[+i], res.json.ready[i]); }); }
      pollTimer = setTimeout(poll, 4000);
    });
  }
  document.addEventListener('DOMContentLoaded', poll);
  window.addEventListener('beforeunload', function (e) { if (pending) { e.preventDefault(); e.returnValue = ''; } });
})();
JS;
}
