<script>
(() => {
    const root = document.documentElement
    const system = matchMedia('(prefers-color-scheme: dark)')
    let mode = 'system'
    try { mode = localStorage.getItem('en-theme') || mode } catch {}
    function apply() {
        const dark = mode === 'dark' || (mode === 'system' && system.matches)
        root.dataset.theme = root.dataset.bsTheme = dark ? 'dark' : 'light'
        root.classList.toggle('dark', dark)
        document.querySelectorAll('[data-theme-choice]').forEach(control => control.value = mode)
    }
    apply()
    system.addEventListener('change', apply)
    document.addEventListener('DOMContentLoaded', apply)
    document.addEventListener('change', event => {
        if (!event.target.matches('[data-theme-choice]')) return
        mode = event.target.value
        try { localStorage.setItem('en-theme', mode) } catch {}
        apply()
    })
})()
</script>
