(() => {
  const applyTheme = (theme) => {
    const value = theme === 'light' ? 'light' : 'dark';
    document.documentElement.setAttribute('data-bs-theme', value);
    const secure = window.location.protocol === 'https:' ? '; Secure' : '';
    document.cookie = 'secdesk_theme=' + encodeURIComponent(value)
      + '; Path=/; Max-Age=31536000; SameSite=Lax' + secure;
  };

  const applyLocaleCookie = (locale) => {
    const value = locale === 'en' ? 'en' : 'cs';
    const secure = window.location.protocol === 'https:' ? '; Secure' : '';
    document.cookie = 'secdesk_locale=' + encodeURIComponent(value)
      + '; Path=/; Max-Age=31536000; SameSite=Lax' + secure;
  };

  document.querySelectorAll('[data-theme-select]').forEach((select) => {
    select.addEventListener('change', () => {
      applyTheme(select.value);
      const form = select.closest('form[data-theme-form]');
      if (form) {
        form.submit();
      }
    });
  });

  document.querySelectorAll('[data-locale-select]').forEach((select) => {
    select.addEventListener('change', () => {
      applyLocaleCookie(select.value);
      const form = select.closest('form[data-locale-form]');
      if (form) {
        form.submit();
      }
    });
  });

  const formatBytes = (value) => {
    if (value >= 1048576) {
      return (Math.round((value / 1048576) * 10) / 10) + ' MB';
    }
    return Math.max(1, Math.ceil(value / 1024)) + ' KB';
  };

  document.querySelectorAll('[data-dropzone]').forEach((form) => {
    const input = form.querySelector('input[type="file"]');
    const target = form.querySelector('[data-drop-target]');
    const list = form.querySelector('[data-file-list]');
    const error = form.querySelector('[data-drop-error]');
    const button = form.querySelector('[data-preview-button]');
    const counter = form.querySelector('[data-selected-count]');
    const clear = form.querySelector('[data-clear-files]');
    if (!input || !target || !list || !button || !counter) {
      return;
    }
    const maxFiles = Number(form.dataset.maxFiles || '0');
    const maxBytes = Number(form.dataset.maxBytes || '0');
    let files = [];

    const render = () => {
      list.replaceChildren();
      let message = '';
      let bytes = 0;
      files.forEach((file) => {
        bytes += file.size;
        const name = file.name.toLowerCase();
        if (!name.endsWith('.csv')) {
          message = form.dataset.msgType || message;
        }
        if (maxBytes > 0 && file.size > maxBytes) {
          message = form.dataset.msgSize || message;
        }
      });
      if (maxFiles > 0 && files.length > maxFiles) {
        message = form.dataset.msgCount || message;
      }
      if (files.length > 0) {
        const summary = document.createElement('p');
        summary.textContent = (form.dataset.labelSelected || 'Selected files') + ': ' + files.length
          + ' · ' + (form.dataset.labelSize || 'Total size') + ': ' + formatBytes(bytes);
        list.appendChild(summary);
        const items = document.createElement('ul');
        items.className = 'list-unstyled mb-0';
        files.forEach((file, index) => {
          const item = document.createElement('li');
          item.className = 'd-flex justify-content-between gap-2';
          const label = document.createElement('span');
          label.textContent = file.name + ' (' + formatBytes(file.size) + ')';
          const remove = document.createElement('button');
          remove.type = 'button';
          remove.className = 'btn btn-sm btn-outline-secondary';
          remove.textContent = form.dataset.labelRemove || 'Remove';
          remove.addEventListener('click', () => {
            files.splice(index, 1);
            sync();
          });
          item.append(label, remove);
          items.appendChild(item);
        });
        list.appendChild(items);
      }
      if (error) {
        error.textContent = message;
        error.classList.toggle('d-none', message === '');
      }
      if (clear) {
        clear.classList.toggle('d-none', files.length === 0);
      }
      button.disabled = files.length === 0 || message !== '';
      counter.value = String(files.length);
      const transfer = new DataTransfer();
      files.forEach((file) => transfer.items.add(file));
      input.files = transfer.files;
    };

    const sync = () => render();
    input.addEventListener('change', () => {
      files = Array.from(input.files || []);
      sync();
    });
    ['dragenter', 'dragover'].forEach((name) => {
      target.addEventListener(name, (event) => {
        event.preventDefault();
        target.classList.add('is-over');
      });
    });
    ['dragleave', 'drop'].forEach((name) => {
      target.addEventListener(name, (event) => {
        event.preventDefault();
        target.classList.remove('is-over');
      });
    });
    target.addEventListener('drop', (event) => {
      files = Array.from(event.dataTransfer ? event.dataTransfer.files : []);
      sync();
    });
    target.addEventListener('keydown', (event) => {
      if (event.key === 'Enter' || event.key === ' ') {
        event.preventDefault();
        input.click();
      }
    });
    if (clear) {
      clear.addEventListener('click', () => {
        files = [];
        sync();
      });
    }
    form.addEventListener('submit', () => {
      button.disabled = true;
      target.setAttribute('aria-busy', 'true');
    });
  });

  document.querySelectorAll('[data-apply-shared]').forEach((button) => {
    button.addEventListener('click', () => {
      const form = button.closest('form');
      if (!form) {
        return;
      }
      const date = form.querySelector('[data-shared-date]');
      const clock = form.querySelector('[data-shared-clock]');
      form.querySelectorAll('[data-manual-date]').forEach((input) => {
        if (input.value === '' && date) {
          input.value = date.value;
        }
      });
      form.querySelectorAll('[data-manual-clock]').forEach((input) => {
        if (input.value === '' && clock) {
          input.value = clock.value;
        }
      });
    });
  });

  document.querySelectorAll('[data-preview-form]').forEach((form) => {
    form.addEventListener('submit', (event) => {
      const sharedDate = form.querySelector('[data-shared-date]');
      const sharedClock = form.querySelector('[data-shared-clock]');
      let missing = false;
      form.querySelectorAll('[data-file-card]').forEach((card) => {
        if (card.dataset.detected === '1') {
          return;
        }
        const date = card.querySelector('[data-scan-date]');
        const clock = card.querySelector('[data-scan-clock]');
        const hasOwn = date && clock && date.value !== '' && clock.value !== '';
        const hasShared = sharedDate && sharedClock && sharedDate.value !== '' && sharedClock.value !== '';
        if (!hasOwn && !hasShared) {
          missing = true;
        }
      });
      if (missing) {
        event.preventDefault();
        window.alert(form.dataset.needTime || 'Enter a scan date and time.');
      }
    });
  });
})();
