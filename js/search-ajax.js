/**
 * @file
 * Searches without reloading the page.
 *
 * The search box, the filters, "Clear filters", the "AI answers" and
 * "Traditional search" links, "Try asking" and "Previous" still work as normal
 * links and forms without JavaScript. With it, the new search page is fetched
 * from this website and swapped in place, the address bar shows the search, and
 * the browser's Back button goes back to the search before. While the results
 * load, a spinner shows "Searching…".
 */
((Drupal, drupalSettings, once) => {
  'use strict';

  let current = null;

  // The page element of this search page, found again after every swap.
  function pageElement() {
    return document.querySelector('[data-wahosearch-page]');
  }

  // Only addresses of the search page itself are loaded in place: the address
  // of its search box, or the address it was opened at (an alias can differ).
  function isSearchUrl(url, page) {
    const paths = (page.dataset.wahosearchHome || '').split(' ');
    return url.origin === window.location.origin && paths.indexOf(url.pathname) !== -1;
  }

  function busy(page, on, trigger) {
    // The button or link that was used spins too, as it is where the visitor looks.
    if (trigger && trigger.isConnected) {
      if (on) {
        trigger.setAttribute('aria-busy', 'true');
      }
      else {
        trigger.removeAttribute('aria-busy');
      }
    }
    let spinner = page.querySelector('.wahosearch-search__loading');
    if (on) {
      page.setAttribute('aria-busy', 'true');
      page.classList.add('is-searching');
      if (!spinner) {
        spinner = document.createElement('p');
        spinner.className = 'wahosearch-search__loading';
        spinner.textContent = Drupal.t('Searching…');
        const status = page.querySelector('.wahosearch-search__status');
        status.parentNode.insertBefore(spinner, status);
      }
      Drupal.announce(Drupal.t('Searching…'));
    }
    else {
      page.removeAttribute('aria-busy');
      page.classList.remove('is-searching');
      if (spinner) {
        spinner.remove();
      }
    }
  }

  function load(url, push, trigger) {
    const page = pageElement();
    if (!page) {
      window.location.href = url.toString();
      return;
    }
    if (current) {
      current.abort();
    }
    const controller = window.AbortController ? new AbortController() : null;
    current = controller;
    busy(page, true, trigger);
    fetch(url.toString(), {
      credentials: 'same-origin',
      headers: { Accept: 'text/html' },
      signal: controller ? controller.signal : undefined,
    })
      .then((response) => {
        if (!response.ok) {
          throw new Error(String(response.status));
        }
        return response.text();
      })
      .then((html) => {
        const next = new DOMParser().parseFromString(html, 'text/html');
        const fresh = next.querySelector('[data-wahosearch-page]');
        if (!fresh) {
          // Not the search page, for example the hosted page on the Free plan.
          throw new Error('no search page');
        }
        const added = document.importNode(fresh, true);
        Drupal.detachBehaviors(page, drupalSettings, 'unload');
        page.replaceWith(added);
        if (push) {
          window.history.pushState({ wahosearch: true }, '', url.toString());
        }
        if (next.title) {
          document.title = next.title;
        }
        // From the parent: behaviors look for [data-wahosearch-page] inside it.
        Drupal.attachBehaviors(added.parentNode, drupalSettings);
        current = null;

        // Screen readers hear the new results heading or message.
        const status = added.querySelector('.wahosearch-search__status');
        const message = status && status.textContent.trim();
        if (message) {
          Drupal.announce(message);
        }
        if (added.getBoundingClientRect().top < 0) {
          added.scrollIntoView({ block: 'start' });
        }
      })
      .catch((error) => {
        if (error && error.name === 'AbortError') {
          return;
        }
        // Something went wrong: open the search the normal way.
        window.location.href = url.toString();
      });
  }

  // A GET form of the search page, turned into an address.
  function formUrl(form, submitter) {
    const url = new URL(form.getAttribute('action') || window.location.href, window.location.href);
    const data = new FormData(form);
    if (submitter && submitter.name) {
      data.append(submitter.name, submitter.value);
    }
    url.search = '';
    data.forEach((value, name) => {
      if (typeof value === 'string' && value !== '') {
        url.searchParams.append(name, value);
      }
    });
    return url;
  }

  function plainClick(event) {
    return event.button === 0 && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey;
  }

  Drupal.behaviors.wahosearchAjax = {
    attach(context) {
      once('wahosearch-ajax', '[data-wahosearch-page]', context).forEach((page) => {
        if (!window.fetch || !window.DOMParser || !window.history.pushState || !window.FormData) {
          return;
        }
        const box = page.querySelector('form.wahosearch-box');
        const action = box ? new URL(box.getAttribute('action') || window.location.href, window.location.href).pathname : '';
        page.dataset.wahosearchHome = [window.location.pathname, action].filter(Boolean).join(' ');
        page.addEventListener('submit', (event) => {
          const form = event.target;
          if ((form.getAttribute('method') || 'get').toLowerCase() !== 'get') {
            return;
          }
          const url = formUrl(form, event.submitter);
          const button = event.submitter || form.querySelector('[type="submit"]');
          if (!isSearchUrl(url, page)) {
            return;
          }
          event.preventDefault();
          load(url, true, button);
        });
        page.addEventListener('click', (event) => {
          const link = event.target.closest('a[href]');
          if (!link || !plainClick(event) || link.target || link.hasAttribute('download')) {
            return;
          }
          // Results open their page; "More" loads in the list (search-more.js).
          if (link.closest('[data-wahosearch-more-list], .wahosearch-answer') || link.hasAttribute('data-wahosearch-more')) {
            return;
          }
          const url = new URL(link.href, window.location.href);
          if (!isSearchUrl(url, page)) {
            return;
          }
          event.preventDefault();
          load(url, true, link);
        });
      });
    },
  };

  // Back and Forward show the search that was there.
  window.addEventListener('popstate', (event) => {
    const page = pageElement();
    if (!event.state || !event.state.wahosearch) {
      return;
    }
    if (page) {
      load(new URL(window.location.href), false);
    }
  });

  // The first page gets a history entry too, so Back can return to it.
  if (window.history.replaceState && !(window.history.state && window.history.state.wahosearch)) {
    window.history.replaceState({ wahosearch: true }, '', window.location.href);
  }
})(Drupal, drupalSettings, once);
