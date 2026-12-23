/**
 * @file
 * Loads the next results into the list without reloading the page.
 *
 * The "More" link still works as a normal link without JavaScript. With it,
 * the next page is fetched from this website, its results are added under
 * the others, and the link moves on to the page after, or goes away.
 */
((Drupal, once) => {
  // Shows "Loading…" with a spinner on the button, or puts the label back.
  function busy(link, on) {
    const label = link.firstChild;
    if (on) {
      link.dataset.wahosearchLabel = label.textContent;
      label.textContent = Drupal.t('Loading…');
      link.setAttribute('aria-busy', 'true');
      Drupal.announce(Drupal.t('Loading more results.'));
    }
    else {
      label.textContent = link.dataset.wahosearchLabel || label.textContent;
      link.removeAttribute('aria-busy');
    }
  }

  function loadMore(link, list) {
    busy(link, true);
    return fetch(link.href, { credentials: 'same-origin', headers: { Accept: 'text/html' } })
      .then((response) => {
        if (!response.ok) {
          throw new Error(String(response.status));
        }
        return response.text();
      })
      .then((html) => {
        const next = new DOMParser().parseFromString(html, 'text/html');
        const items = next.querySelectorAll('[data-wahosearch-more-list] > li');
        if (!items.length) {
          throw new Error('no results');
        }
        let first = null;
        items.forEach((item) => {
          const added = document.importNode(item, true);
          list.appendChild(added);
          first = first || added;
        });
        Drupal.attachBehaviors(list);

        const nextLink = next.querySelector('[data-wahosearch-more]');
        if (nextLink) {
          link.href = nextLink.getAttribute('href');
          busy(link, false);
        }
        else {
          link.remove();
        }
        Drupal.announce(Drupal.formatPlural(items.length, '1 more result loaded.', '@count more results loaded.'));
        // Keyboard and screen reader users carry on from the first new result.
        const target = first && first.querySelector('a');
        if (target) {
          target.focus({ preventScroll: true });
        }
      });
  }

  Drupal.behaviors.wahosearchMore = {
    attach(context) {
      once('wahosearch-more', '[data-wahosearch-more]', context).forEach((link) => {
        const page = link.closest('[data-wahosearch-page]');
        const list = page && page.querySelector('[data-wahosearch-more-list]');
        if (!list || !window.fetch || !window.DOMParser) {
          return;
        }
        link.setAttribute('role', 'button');
        link.addEventListener('click', (event) => {
          if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
            return;
          }
          event.preventDefault();
          if (link.getAttribute('aria-busy') === 'true') {
            return;
          }
          const href = link.href;
          loadMore(link, list).catch(() => {
            // Something went wrong: open the next page the normal way.
            window.location.href = href;
          });
        });
        // A link with role="button" also answers the space key.
        link.addEventListener('keydown', (event) => {
          if (event.key === ' ') {
            event.preventDefault();
            link.click();
          }
        });
      });
    },
  };
})(Drupal, once);
