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

  document.querySelectorAll('select[data-page-size]').forEach((select) => {
    select.addEventListener('change', () => {
      const form = select.form || select.closest('form');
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

    const baseName = (file) => {
      const parts = String(file.name || '').split(/[\\/]/);
      return parts[parts.length - 1] || String(file.name || '');
    };
    const extensionOf = (file) => {
      const name = baseName(file).toLowerCase();
      const dot = name.lastIndexOf('.');
      return dot < 0 ? '' : name.slice(dot + 1);
    };
    const isCsv = (file) => extensionOf(file) === 'csv';
    const removeFile = (file) => {
      files = files.filter((item) => item !== file);
      sync();
    };
    const addRow = (table, file) => {
      const row = document.createElement('tr');
      const name = document.createElement('td');
      name.textContent = baseName(file);
      const size = document.createElement('td');
      size.className = 'text-nowrap';
      size.textContent = formatBytes(file.size);
      const action = document.createElement('td');
      action.className = 'text-end';
      const remove = document.createElement('button');
      remove.type = 'button';
      remove.className = 'btn btn-sm btn-outline-secondary';
      remove.textContent = form.dataset.labelRemove || 'Remove';
      remove.addEventListener('click', () => removeFile(file));
      action.appendChild(remove);
      row.append(name, size, action);
      table.appendChild(row);
    };
    const render = () => {
      list.replaceChildren();
      const ready = files.filter(isCsv);
      const skipped = files.filter((file) => !isCsv(file));
      let message = '';
      let bytes = 0;
      ready.forEach((file) => {
        bytes += file.size;
        if (maxBytes > 0 && file.size > maxBytes) {
          message = form.dataset.msgSize || message;
        }
      });
      if (maxFiles > 0 && ready.length > maxFiles) {
        message = form.dataset.msgCount || message;
      }
      if (files.length > 0) {
        const summary = document.createElement('div');
        summary.className = 'sd-selection-summary mb-3';
        const extensions = Array.from(new Set(skipped.map((file) => extensionOf(file).toUpperCase() || 'UNKNOWN'))).sort();
        const lines = [
          String(files.length) + ' ' + (form.dataset.labelSelected || 'files selected'),
          String(ready.length) + ' ' + (form.dataset.labelReady || 'CSV files ready for import'),
        ];
        if (skipped.length > 0) {
          lines.push(String(skipped.length) + ' ' + (form.dataset.labelSkipped || 'unsupported files skipped')
            + (extensions.length ? ' (' + extensions.join(', ') + ')' : ''));
        }
        lines.push((form.dataset.labelSize || 'Total upload size') + ': ' + formatBytes(bytes));
        lines.forEach((line) => {
          const row = document.createElement('div');
          row.textContent = line;
          summary.appendChild(row);
        });
        list.appendChild(summary);
        if (ready.length > 0) {
          const table = document.createElement('table');
          table.className = 'table table-striped table-hover align-middle sd-table mb-0';
          const body = document.createElement('tbody');
          ready.forEach((file) => addRow(body, file));
          table.appendChild(body);
          list.appendChild(table);
        }
        if (skipped.length > 0) {
          const details = document.createElement('details');
          details.className = 'mt-3';
          const summaryLabel = document.createElement('summary');
          summaryLabel.textContent = form.dataset.labelSkippedList || 'Skipped files';
          details.appendChild(summaryLabel);
          const table = document.createElement('table');
          table.className = 'table table-striped table-hover align-middle sd-table mt-2 mb-0';
          const body = document.createElement('tbody');
          skipped.forEach((file) => addRow(body, file));
          table.appendChild(body);
          details.appendChild(table);
          list.appendChild(details);
        }
      }
      if (error) {
        error.textContent = message;
        error.classList.toggle('d-none', message === '');
      }
      if (clear) {
        clear.classList.toggle('d-none', files.length === 0);
      }
      button.disabled = ready.length === 0 || message !== '';
      counter.value = String(ready.length);
      const transfer = new DataTransfer();
      ready.forEach((file) => transfer.items.add(file));
      input.files = transfer.files;
    };

    const sync = () => render();
    const fileFromEntry = (entry) => new Promise((resolve, reject) => entry.file(resolve, reject));
    const readEntries = (reader) => new Promise((resolve, reject) => reader.readEntries(resolve, reject));
    const walkEntry = async (entry, found) => {
      if (!entry) {
        return;
      }
      if (entry.isFile) {
        found.push(await fileFromEntry(entry));
        return;
      }
      if (!entry.isDirectory) {
        return;
      }
      const reader = entry.createReader();
      let batch = await readEntries(reader);
      while (batch.length > 0) {
        for (const child of batch) {
          await walkEntry(child, found);
        }
        batch = await readEntries(reader);
      }
    };
    const collectDropped = async (transfer) => {
      const items = transfer && transfer.items ? Array.from(transfer.items) : [];
      const entries = items.map((item) => (item.webkitGetAsEntry ? item.webkitGetAsEntry() : null)).filter(Boolean);
      if (entries.length === 0) {
        return Array.from(transfer && transfer.files ? transfer.files : []);
      }
      const found = [];
      for (const entry of entries) {
        await walkEntry(entry, found);
      }
      return found.length > 0 ? found : Array.from(transfer.files || []);
    };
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
      collectDropped(event.dataTransfer).then((found) => {
        files = found;
        sync();
      });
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
    form.querySelectorAll('[data-file-card]').forEach((card) => {
      const badge = card.querySelector('.badge');
      const markManual = () => {
        if (badge && card.dataset.manualLabel) {
          badge.textContent = card.dataset.manualLabel;
        }
      };
      card.querySelectorAll('[data-scan-date], [data-scan-clock]').forEach((input) => {
        input.addEventListener('input', markManual);
      });
      card.querySelectorAll('[data-time-choice]').forEach((choice) => {
        choice.addEventListener('change', () => {
          if (choice.checked && choice.value === 'manual') {
            markManual();
          }
        });
      });
    });
    form.addEventListener('submit', (event) => {
      const sharedDate = form.querySelector('[data-shared-date]');
      const sharedClock = form.querySelector('[data-shared-clock]');
      let missing = false;
      form.querySelectorAll('[data-file-card]').forEach((card) => {
        const status = card.dataset.timeStatus || '';
        if (status === 'detected' || status === 'derived') {
          return;
        }
        const date = card.querySelector('[data-scan-date]');
        const clock = card.querySelector('[data-scan-clock]');
        const hasOwn = date && clock && date.value !== '' && clock.value !== '';
        if (status === 'conflict') {
          const choice = card.querySelector('[data-time-choice]:checked');
          if (!choice || (choice.value === 'manual' && !hasOwn)) {
            missing = true;
          }
          return;
        }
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
