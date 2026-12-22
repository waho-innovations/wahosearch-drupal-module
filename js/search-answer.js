/**
 * @file
 * The written AI answer above the results, and the "Try asking" questions.
 *
 * Both come from the platform's public widget addresses, the same ones the
 * chatbot uses: they only use public content and only answer this website's
 * address. The answer arrives as Server-Sent Events: "pages" when the sources
 * are found, "delta" as the answer is written, "ping" while the model is still
 * reading, and "done" with the final answer.
 */
((Drupal, once) => {
  'use strict';

  function safeUrl(url) {
    return typeof url === 'string' && /^https?:\/\//i.test(url) ? url : null;
  }

  // The website's colour and the "Try asking" questions, both set per website
  // in the WahoSearch dashboard.
  function questions(page) {
    const box = page.querySelector('[data-wahosearch-questions]');
    const url = page.getAttribute('data-wahosearch-config');
    const form = page.querySelector('form.wahosearch-box');
    if (!url || !form || !window.fetch) {
      return;
    }
    fetch(url, { credentials: 'omit' })
      .then((response) => (response.ok ? response.json() : {}))
      .then((config) => {
        if (/^#[0-9a-f]{6}$/i.test(config.color || '')) {
          page.style.setProperty('--wahosearch-accent', config.color);
        }
        if (!box) {
          return;
        }
        const list = Array.isArray(config.questions) ? config.questions.filter((q) => typeof q === 'string' && q.trim()).slice(0, 4) : [];
        if (!list.length) {
          return;
        }
        const ul = box.querySelector('ul');
        list.forEach((question) => {
          const link = document.createElement('a');
          const target = new URL(form.getAttribute('action'), window.location.href);
          target.searchParams.set('q', question);
          link.href = target.toString();
          link.textContent = question;
          const item = document.createElement('li');
          item.appendChild(link);
          ul.appendChild(item);
        });
        box.hidden = false;
      })
      .catch(() => {});
  }

  // Reads Server-Sent Events from a fetch response, piece by piece.
  function readEvents(response, onEvent) {
    let buffer = '';
    const take = (chunk) => {
      buffer += chunk.replace(/\r\n/g, '\n');
      let end = buffer.indexOf('\n\n');
      while (end !== -1) {
        const block = buffer.slice(0, end);
        buffer = buffer.slice(end + 2);
        let name = 'message';
        let data = '';
        block.split('\n').forEach((line) => {
          if (line.indexOf('event:') === 0) {
            name = line.slice(6).trim();
          }
          else if (line.indexOf('data:') === 0) {
            data += line.slice(5).trim();
          }
        });
        try {
          onEvent(name, JSON.parse(data));
        }
        catch (e) {
          // A broken event is skipped.
        }
        end = buffer.indexOf('\n\n');
      }
    };
    if (!response.body || !response.body.getReader || !window.TextDecoder) {
      return response.text().then(take);
    }
    const reader = response.body.getReader();
    const decoder = new TextDecoder();
    const pump = () => reader.read().then((part) => {
      if (part.done) {
        take(decoder.decode());
        return null;
      }
      take(decoder.decode(part.value, { stream: true }));
      return pump();
    });
    return pump();
  }

  // The answer, with each [1] turned into a link to the source it cites.
  function writeAnswer(node, text, sources) {
    node.textContent = '';
    const paragraph = document.createElement('p');
    text.split(/(\[\d+\])/).forEach((part) => {
      const cite = /^\[(\d+)\]$/.exec(part);
      const source = cite ? sources[cite[1]] : null;
      if (source) {
        const link = document.createElement('a');
        link.href = source.url;
        link.className = 'wahosearch-answer__cite';
        link.textContent = cite[1];
        link.title = source.title;
        link.setAttribute('aria-label', Drupal.t('Source @number: @title', { '@number': cite[1], '@title': source.title }));
        paragraph.appendChild(link);
      }
      else {
        paragraph.appendChild(document.createTextNode(part));
      }
    });
    node.appendChild(paragraph);
  }

  function showSources(box, pages, cited) {
    const wrap = box.querySelector('.wahosearch-answer__sources');
    const list = wrap.querySelector('ol');
    const seen = {};
    list.textContent = '';
    pages.forEach((page) => {
      const url = safeUrl(page.url);
      if (!url || seen[url] || (cited && cited.indexOf(page.n) === -1)) {
        return;
      }
      seen[url] = true;
      // The same number as in the answer, so [2] in the text matches 2 here.
      const number = document.createElement('span');
      number.className = 'wahosearch-answer__cite';
      number.setAttribute('aria-hidden', 'true');
      number.textContent = page.n;
      const link = document.createElement('a');
      link.href = url;
      link.textContent = page.title || url;
      // A PDF source opens at its page; say which, so two passages of one file differ.
      const pdfPage = /#page=(\d+)/.exec(url);
      if (pdfPage) {
        link.textContent += ', ' + Drupal.t('page @number', { '@number': pdfPage[1] });
      }
      const item = document.createElement('li');
      item.value = page.n;
      item.appendChild(number);
      item.appendChild(link);
      list.appendChild(item);
    });
    wrap.hidden = !list.children.length;
  }

  function answer(box, page) {
    const url = box.getAttribute('data-wahosearch-answer');
    const question = box.getAttribute('data-wahosearch-question');
    const status = box.querySelector('.wahosearch-answer__status');
    const textNode = box.querySelector('.wahosearch-answer__text');
    if (!url || !question || !window.fetch) {
      return;
    }
    let pages = [];
    let written = '';
    let done = null;
    const byNumber = () => {
      const map = {};
      pages.forEach((p) => {
        if (safeUrl(p.url)) {
          map[p.n] = { url: p.url, title: p.title };
        }
      });
      return map;
    };

    box.hidden = false;
    box.classList.add('is-loading');
    status.textContent = Drupal.t('Writing the answer…');

    // text/plain keeps this a simple request, so no preflight is needed.
    fetch(url, {
      method: 'POST',
      headers: { 'Content-Type': 'text/plain' },
      credentials: 'omit',
      body: JSON.stringify({ message: question, langcode: page.getAttribute('data-wahosearch-lang') === 'fr' ? 'fr' : 'en' }),
    })
      .then((response) => {
        const type = response.headers.get('Content-Type') || '';
        if (!response.ok || type.indexOf('text/event-stream') === -1) {
          return null;
        }
        return readEvents(response, (name, data) => {
          if (name === 'pages' && Array.isArray(data.pages)) {
            pages = data.pages.slice(0, 8);
            showSources(box, pages, null);
          }
          else if (name === 'delta' && typeof data.text === 'string') {
            written += data.text;
            writeAnswer(textNode, written, byNumber());
            status.textContent = '';
          }
          else if (name === 'done') {
            done = data;
          }
        });
      })
      .catch(() => {})
      .then(() => {
        box.classList.remove('is-loading');
        if (done && done.mode === 'answer' && typeof done.text === 'string' && done.text) {
          if (Array.isArray(done.pages) && done.pages.length) {
            pages = done.pages;
          }
          writeAnswer(textNode, done.text, byNumber());
          showSources(box, pages, Array.isArray(done.citations) && done.citations.length ? done.citations : null);
          status.textContent = '';
          return;
        }
        // No written answer: the results below still answer the search.
        textNode.textContent = '';
        status.textContent = pages.length
          ? Drupal.t('No clear answer was found. These pages may help, and the results are below.')
          : Drupal.t('No AI answer for this search. See the results below.');
      });
  }

  Drupal.behaviors.wahosearchAnswer = {
    attach(context) {
      once('wahosearch-answer', '[data-wahosearch-page]', context).forEach((page) => {
        questions(page);
        const box = page.querySelector('[data-wahosearch-answer]');
        if (box) {
          answer(box, page);
        }
      });
    },
  };
})(Drupal, once);
