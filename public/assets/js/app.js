(() => {
  const applyTheme = (theme) => {
    const value = theme === 'light' ? 'light' : 'dark';
    document.documentElement.setAttribute('data-bs-theme', value);
    const secure = window.location.protocol === 'https:' ? '; Secure' : '';
    document.cookie = 'secdesk_theme=' + encodeURIComponent(value)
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
})();
