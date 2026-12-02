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
})();
