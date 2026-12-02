(() => {
  const themeSelect = document.querySelector('[data-theme-select]');
  if (themeSelect) {
    themeSelect.addEventListener('change', () => {
      document.documentElement.setAttribute('data-theme', themeSelect.value);
      document.documentElement.setAttribute(
        'data-bs-theme',
        themeSelect.value === 'dark' ? 'dark' : 'light'
      );
    });
  }
})();
