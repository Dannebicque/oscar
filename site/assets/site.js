// Menu mobile et démo intégrée : le site fonctionne sans ce fichier (liens ordinaires).
(function () {
  var btn = document.querySelector('.menu')
  var nav = document.getElementById('nav')
  if (btn && nav) {
    btn.addEventListener('click', function () {
      var open = btn.getAttribute('aria-expanded') === 'true'
      btn.setAttribute('aria-expanded', String(!open))
      nav.classList.toggle('open', !open)
    })
  }
  var theme = document.querySelector('.theme')
  if (theme) {
    var root = document.documentElement
    var system = window.matchMedia('(prefers-color-scheme: dark)')
    var isDark = function () { return root.dataset.theme ? root.dataset.theme === 'dark' : system.matches }
    var show = function () { theme.setAttribute('aria-pressed', String(isDark())) }
    theme.hidden = false
    show()
    system.addEventListener('change', show)
    theme.addEventListener('click', function () {
      root.dataset.theme = isDark() ? 'light' : 'dark'
      try { localStorage.setItem('theme', root.dataset.theme) } catch (e) {}
      show()
    })
  }
  var frame = document.querySelector('.frame[data-demo]')
  var launch = frame && frame.querySelector('[data-launch]')
  if (launch) {
    launch.addEventListener('click', function (e) {
      e.preventDefault()
      var f = document.createElement('iframe')
      f.src = frame.getAttribute('data-demo')
      f.title = frame.getAttribute('data-title')
      f.loading = 'lazy'
      frame.classList.add('live')
      frame.replaceChildren(f)
      f.focus()
    })
  }
})()
