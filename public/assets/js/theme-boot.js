(function () {
  try {
    // Authenticated server-selected theme must not be overwritten by an anonymous cookie.
    if (document.documentElement.getAttribute('data-theme-locked') === '1') {
      return;
    }
    var match = document.cookie.match(/(?:^|; )secdesk_theme=([^;]*)/);
    var theme = match ? decodeURIComponent(match[1]) : '';
    if (theme !== 'light' && theme !== 'dark') {
      theme = document.documentElement.getAttribute('data-bs-theme') || 'dark';
    }
    if (theme !== 'light' && theme !== 'dark') {
      theme = 'dark';
    }
    document.documentElement.setAttribute('data-bs-theme', theme);
  } catch (error) {
    document.documentElement.setAttribute('data-bs-theme', 'dark');
  }
})();
