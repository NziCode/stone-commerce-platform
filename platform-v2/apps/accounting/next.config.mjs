const config = {
  output: 'export',
  trailingSlash: true,
  ...(process.env.ACCOUNTANT_TRIAL_BUILD === '1' ? { distDir: '.trial-out' } : {}),
  ...(process.env.ACCOUNTANT_TRIAL_BUILD === 'qa' ? { distDir: '.qa-trial-out' } : {}),
  ...(process.env.NEXT_PUBLIC_REMOTE_TRIAL === '1' ? { basePath: '/trial', distDir: '.remote-trial-out' } : {}),
}
export default config
