/**
 * @copyright  Copyright (C) 2021 Alikon. All rights reserved.
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

((Joomla, document) => {

  document.addEventListener('DOMContentLoaded', () => {

    const toolbar = document.getElementById('toolbar-upload');
    if (!toolbar) return;

    const proxyUrl = (() => {
      const paths = Joomla.getOptions('system.paths');
      const base  = paths && paths.base ? paths.base : '/administrator';
      return base + '/index.php?option=com_ajax&plugin=exportProxy&group=content&format=json';
    })();

    toolbar.addEventListener('click', fetchData);

    const downloadToolbar = document.getElementById('toolbar-download');
    if (downloadToolbar) {
      downloadToolbar.addEventListener('click', handleDownload);
    }

    /**
     * Small sprintf-like helper so user-facing messages can stay in the
     * language files instead of being hardcoded in JS.
     */
    function t(key, ...args) {
      const str = Joomla.Text._(key) || key;
      let i = 0;
      return str.replace(/%\d*\$?[sd]/g, () => args[i++]);
    }

    async function handleDownload(e) {
      if (e) e.preventDefault();

      const options = window.Joomla.getOptions('a-export');

      if (!options || options.downloadFormat === 'none') return;

      const csrfToken = Joomla.getOptions('csrf.token', '');
      const postParams = new URLSearchParams();

      if (csrfToken) {
        postParams.append(csrfToken, '1');
      }

      let ids = [];

      if (options.view === 'articles') {
        ids = Array.from(document.querySelectorAll('input[name="cid[]"]:checked')).map(cb => cb.value);

        if (ids.length === 0) {
          showMessage(t('PLG_CONTENT_EXPORT_BULK_NO_SELECTION'), 'error');
          return;
        }

        if (ids.length > options.maxBulk) {
          showMessage(t('PLG_CONTENT_EXPORT_BULK_TOO_MANY_SELECTED', options.maxBulk), 'error');
          return;
        }
      } else {
        if (!options.article || !options.article.id) {
          showMessage(t('PLG_CONTENT_EXPORT_ARTICLE_SAVE_REQUIRED'), 'error');
          return;
        }

        ids = [options.article.id];
      }

      ids.forEach(id => postParams.append('ids[]', id));

      try {
        const resp = await fetch(
          'index.php?option=com_ajax&plugin=exportDownload&group=content&format=json',
          { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: postParams }
        );

        if (!resp.ok) {
          showMessage(t('PLG_CONTENT_EXPORT_BULK_LOCAL_HTTP_ERROR'), 'error');
          return;
        }

        const json = await resp.json();

        if (!json || !json.success || !json.data) {
          showMessage(json && json.message ? json.message : t('PLG_CONTENT_EXPORT_BULK_LOCAL_HTTP_ERROR'), 'error');
          return;
        }

        // com_ajax wraps the return value as data[0]
        const payload  = Array.isArray(json.data) ? json.data[0] : json.data;
        const binary   = atob(payload.content);
        const bytes    = new Uint8Array(binary.length);
        for (let i = 0; i < binary.length; i++) bytes[i] = binary.charCodeAt(i);
        const blob     = new Blob([bytes], { type: payload.mime });
        const url      = URL.createObjectURL(blob);
        const a        = document.createElement('a');
        a.href         = url;
        a.download     = payload.filename;
        document.body.appendChild(a);
        a.click();
        a.remove();
        URL.revokeObjectURL(url);

        showMessage(t('PLG_CONTENT_EXPORT_DOWNLOAD_COMPLETE', ids.length, options.downloadFormat.toUpperCase()), 'success');
      } catch (err) {
        showMessage(t('PLG_CONTENT_EXPORT_BULK_FATAL_ERROR', err.message), 'error');
      }
    }

    async function fetchData(e) {
      if (e) e.preventDefault();

      const options = window.Joomla.getOptions('a-export');

      if (!options || !options.get || !options.post) {
        showMessage(Joomla.Text._('PLG_CONTENT_EXPORT_INVALID_CONFIG_REQUIRED'), 'error');
        return;
      }

      const oldLoader = document.getElementById('loader');
      if (oldLoader) oldLoader.remove();

      toolbar.insertAdjacentHTML('afterbegin', '<span id=\'loader\' class=\'spinner-grow spinner-grow-sm\' role=\'status\' aria-hidden=\'true\'></span>');

      /**
       * Returns the selected article IDs.
       *
       * @returns {string[]} Selected article IDs.
       */
       const getSelectedArticles = () => Array.from(
        document.querySelectorAll('input[name="cid[]"]:checked')
       ).map((checkbox) => checkbox.value);
      // Wrapped in try/finally so the loader is always cleared, even if
      // checkArticle/postArticle/patchArticle throw (single-article path).
       try {
        if (options.view === 'articles') {
          const selectedArticles = getSelectedArticles();

          if (selectedArticles.length === 0) {
            showMessage(t('PLG_CONTENT_EXPORT_BULK_NO_SELECTION'), 'error');

            return;
          }
          const maxIds = options.maxBulk; // || MAX_BULK_IDS;
          if (selectedArticles.length > maxIds) {
            showMessage(t('PLG_CONTENT_EXPORT_BULK_TOO_MANY_SELECTED', maxIds), 'error');

            return;
          }

          options.articles = selectedArticles;
        }

        if (await checkCategory(options)) {
          if (options.view === 'articles') {
            await processBulkExport(options);
          } else {
            await checkArticle(options, options.article, 1, 1);
          }
        }
      } catch (error) {
        console.error('[export] fetchData failed:', error);
      } finally {
        const loader = document.getElementById('loader');
        if (loader) loader.style.display = 'none';
      }
    }

    // Handles bulk export from the articles list view.
    async function processBulkExport(options) {
      const checkboxes = document.querySelectorAll('input[name="cid[]"]:checked');

      if (checkboxes.length === 0) {
        showMessage(Joomla.Text._('PLG_CONTENT_EXPORT_BULK_NO_SELECTION'), 'error');
        return;
      }

      const maxIds = options.maxBulk; // || MAX_BULK_IDS;
      if (checkboxes.length > maxIds) {
        showMessage(t('PLG_CONTENT_EXPORT_BULK_TOO_MANY_SELECTED', maxIds), 'error');
        return;
      }

      const ids = Array.from(checkboxes).map(cb => cb.value);
      showMessage(t('PLG_CONTENT_EXPORT_BULK_SELECTED', ids.length), 'info');

      // Use Joomla's documented CSRF token API rather than guessing which
      // hidden field on the page happens to be the token.
      const csrfToken = Joomla.getOptions('csrf.token', '');

      try {
        const postParams = new URLSearchParams();
        if (csrfToken) {
          postParams.append(csrfToken, '1');
        }
        ids.forEach(id => {
          postParams.append('ids[]', id);
        });

        const localResp = await fetch('index.php?option=com_ajax&plugin=export&group=content&format=json', {
          method: 'POST',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
          body: postParams
        });

        if (!localResp.ok) {
          showMessage(Joomla.Text._('PLG_CONTENT_EXPORT_BULK_LOCAL_HTTP_ERROR'), 'error');
          return;
        }

        const localData = await localResp.json();

        if (!localData || !localData.success) {
          showMessage(localData && localData.message ? localData.message : Joomla.Text._('PLG_CONTENT_EXPORT_BULK_LOCAL_HTTP_ERROR'), 'error');
          return;
        }

        // com_ajax wraps the return value of the (single) event listener as
        // data[0]. Handle a direct array too, in case that ever changes.
        let articlesArray = [];
        if (Array.isArray(localData.data)) {
          articlesArray = Array.isArray(localData.data[0]) ? localData.data[0] : localData.data;
        }

        if (!articlesArray || articlesArray.length === 0) {
          showMessage(Joomla.Text._('PLG_CONTENT_EXPORT_BULK_NO_ARTICLES'), 'error');
          return;
        }

        const totalArticles = articlesArray.length;

        // Sequential on purpose: avoids hammering the remote API with
        // concurrent requests and keeps progress messages readable.
        for (let i = 0; i < totalArticles; i++) {
          const currentCount = i + 1;
          const articlePayload = articlesArray[i];

          if (!articlePayload || !articlePayload.title) {
            console.warn(Joomla.Text._('PLG_CONTENT_EXPORT_ARTICLE_MISSING_TITLE'));
            continue;
          }

          if (options.catid) {
            articlePayload.catid = parseInt(options.catid, 10);
          }

          try {
            await checkArticle(options, articlePayload, currentCount, totalArticles);
          } catch (singleErr) {
            console.error(`[export] article ${currentCount}/${totalArticles} failed:`, singleErr);
          }
        }

        showMessage(t('PLG_CONTENT_EXPORT_BULK_COMPLETE', totalArticles), 'success');

      } catch (err) {
        console.error('[export] bulk export failed:', err);
        showMessage(t('PLG_CONTENT_EXPORT_BULK_FATAL_ERROR', err.message), 'error');
      }
    }

    async function checkCategory(options) {
      const csrfToken = Joomla.getOptions('csrf.token', '');
      const params = new URLSearchParams();
      if (csrfToken) params.append(csrfToken, '1');
      params.append('action', 'checkCategory');
      params.append('catid', options.catid);

      try {
        const response = await fetch(proxyUrl, {
          method: 'POST',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
          body: params
        });

        if (!response.ok) {
          showMessage(Joomla.Text._('PLG_CONTENT_EXPORT_CATEGORY_CHECK_ERROR') + ': ' + response.status, 'error');
          return false;
        }

        const json = await response.json();
        const payload = Array.isArray(json.data) ? json.data[0] : json.data;

        if (payload && payload.ok) {
          showMessage(Joomla.Text._('PLG_CONTENT_EXPORT_CATEGORY_CHECK'), 'success');
          return true;
        }
        showMessage(Joomla.Text._('PLG_CONTENT_EXPORT_CATEGORY_CHECK_ERROR') + ': ' + (payload && payload.status), 'error');
        return false;
      } catch (error) {
        console.error('[export] category check failed:', error);
        showMessage(t('PLG_CONTENT_EXPORT_CATEGORY_NETWORK_ERROR', error.message), 'error');
        return false;
      }
    }

    async function checkArticle(options, articleObj, current = 1, total = 1) {
      const targetArticle = articleObj || options.article;
      const titleToSearch = targetArticle?.title || options.title;

      if (!titleToSearch) {
        console.error('[export] checkArticle called without a title.');
        return;
      }

      const csrfToken = Joomla.getOptions('csrf.token', '');
      const params = new URLSearchParams();
      if (csrfToken) params.append(csrfToken, '1');
      params.append('action', 'checkArticle');
      params.append('title', titleToSearch);

      showMessage(t('PLG_CONTENT_EXPORT_ARTICLE_CHECKING', current, total, titleToSearch), 'info');

      try {
        const response = await fetch(proxyUrl, {
          method: 'POST',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
          body: params
        });

        if (!response.ok) {
          showMessage(t('PLG_CONTENT_EXPORT_ARTICLE_CHECK_HTTP_ERROR', titleToSearch, response.status), 'error');
          return;
        }

        const json = await response.json();
        const payload = Array.isArray(json.data) ? json.data[0] : json.data;

        if (!payload || !payload.ok) {
          showMessage(t('PLG_CONTENT_EXPORT_ARTICLE_CHECK_HTTP_ERROR', titleToSearch, payload && payload.status), 'error');
          return;
        }

        const resp = payload.data;
        if (!resp || !resp.data || resp.data.length === 0) {
          await postArticle(options, targetArticle, current, total);
        } else {
          const remoteId = resp.data[0].id;
          await patchArticle(options, remoteId, targetArticle, current, total);
        }
      } catch (error) {
        console.error(`[export] checkArticle (${current}/${total}) failed:`, error);
        showMessage(t('PLG_CONTENT_EXPORT_ARTICLE_VERIFY_NETWORK_ERROR', error.message), 'error');
        throw error;
      }
    }

    async function postArticle(options, targetArticle, current, total) {
      if (!targetArticle || !targetArticle.title || !targetArticle.catid) {
        showMessage(Joomla.Text._('PLG_CONTENT_EXPORT_ARTICLE_SAVE_REQUIRED'), 'error');
        return false;
      }

      const payload = Object.assign({}, targetArticle);

      const csrfToken = Joomla.getOptions('csrf.token', '');
      const params = new URLSearchParams();
      if (csrfToken) params.append(csrfToken, '1');
      params.append('action', 'postArticle');
      params.append('body', JSON.stringify(payload));

      try {
        const response = await fetch(proxyUrl, {
          method: 'POST',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
          body: params
        });

        const json = await response.json();
        const result = Array.isArray(json.data) ? json.data[0] : json.data;

        if (result && result.ok) {
          showMessage(`${Joomla.Text._('PLG_CONTENT_EXPORT_ARTICLE_CREATED')}: "${targetArticle.title}" (${current}/${total})`, 'success');
          return true;
        }
        const remoteError = result && result.data && result.data.errors && result.data.errors[0] && result.data.errors[0].title;
        showMessage(`${Joomla.Text._('PLG_CONTENT_EXPORT_ARTICLE_NOT_CREATED')} (${result && result.status}): ${remoteError || ''}`, 'error');
        return false;
      } catch (error) {
        console.error(`[export] postArticle (${current}/${total}) failed:`, error);
        showMessage(t('PLG_CONTENT_EXPORT_ARTICLE_CREATE_NETWORK_ERROR', error.message), 'error');
        throw error;
      }
    }

    async function patchArticle(options, articleid, targetArticle, current, total) {
      if (!targetArticle || !targetArticle.title) {
        showMessage(Joomla.Text._('PLG_CONTENT_EXPORT_ARTICLE_UPDATE_REQUIRED'), 'error');
        return false;
      }

      const csrfToken = Joomla.getOptions('csrf.token', '');
      const params = new URLSearchParams();
      if (csrfToken) params.append(csrfToken, '1');
      params.append('action', 'patchArticle');
      params.append('remoteId', articleid);
      params.append('body', JSON.stringify(targetArticle));

      try {
        const response = await fetch(proxyUrl, {
          method: 'POST',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
          body: params
        });

        const json = await response.json();
        const payload = Array.isArray(json.data) ? json.data[0] : json.data;

        if (payload && payload.ok) {
          showMessage(`${Joomla.Text._('PLG_CONTENT_EXPORT_ARTICLE_EXPORTED')}: "${targetArticle.title}" (${current}/${total})`, 'success');
          return true;
        }
        const remoteError = payload && payload.data && payload.data.errors && payload.data.errors[0] && payload.data.errors[0].title;
        showMessage(t('PLG_CONTENT_EXPORT_ARTICLE_UPDATE_HTTP_ERROR', payload && payload.status) + (remoteError ? ': ' + remoteError : ''), 'error');
        return false;
      } catch (error) {
        console.error(`[export] patchArticle (${current}/${total}) failed:`, error);
        showMessage(t('PLG_CONTENT_EXPORT_ARTICLE_UPDATE_NETWORK_ERROR', error.message), 'error');
        throw error;
      }
    }

    function showMessage(message, type = 'info') {
      const loader = document.getElementById('loader');
      if (loader) {
        loader.style.display = 'none';
      }

      const existingMsg = document.getElementById('msg');
      if (existingMsg) {
        existingMsg.remove();
      }

      const alertClass = type === 'error' ? 'alert-danger' : type === 'success' ? 'alert-success' : 'alert-info';
      const toolbarContainer = toolbar.closest('.subhead');
      const insertTarget = toolbarContainer || toolbar.parentElement;

      const msgBox = document.createElement('div');

      msgBox.id = 'msg';
      msgBox.className = `alert ${alertClass}`;
      msgBox.setAttribute('role', 'alert');
      msgBox.style.margin = '10px';
      msgBox.style.border = '2px solid';
      msgBox.style.borderRadius = '4px';
      msgBox.textContent = message;

      insertTarget.insertAdjacentElement('afterend', msgBox);

      if (msgBox) {
        setTimeout(() => {
          msgBox.remove();
        }, 5000);
      }
    }
  });
})(window.Joomla, document);
