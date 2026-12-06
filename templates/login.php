<?php use Notebook\View; ?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Log in - Notebook</title>
  <link rel="icon" type="image/svg+xml" href="<?= View::e(View::asset('/static/notes/favicon.svg')) ?>">
  <link rel="stylesheet" href="<?= View::e(View::asset('/static/notes/style.css')) ?>">
</head>
<body class="login-page">
  <main class="login">
    <svg class="login-logo" viewBox="0 0 24 24" width="40" height="40" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 7v14"/><path d="M3 18a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1h5a4 4 0 0 1 4 4 4 4 0 0 1 4-4h5a1 1 0 0 1 1 1v13a1 1 0 0 1-1 1h-6a3 3 0 0 0-3 3 3 3 0 0 0-3-3z"/></svg>
    <h1>Notebook</h1>
    <p class="login-subtitle">Log in to continue</p>
    <form method="post">
      <?php if ($error): ?><p class="error" role="alert"><?= View::e($error) ?></p><?php endif; ?>
      <input type="hidden" name="csrf_token" value="<?= View::e($csrf) ?>">
      <input type="hidden" name="next" value="<?= View::e($next) ?>">
      <div class="field">
        <label for="id_username">Username</label>
        <input id="id_username" name="username" type="text" value="<?= View::e($username) ?>" autocomplete="username"<?= $username === '' ? ' autofocus' : '' ?> required>
      </div>
      <div class="field">
        <label for="id_password">Password</label>
        <input id="id_password" name="password" type="password" autocomplete="current-password"<?= $username !== '' ? ' autofocus' : '' ?> required>
      </div>
      <div class="field field-check">
        <input id="id_remember" name="remember" type="checkbox" value="1">
        <label for="id_remember">Keep me logged in</label>
      </div>
      <button type="submit">Log in</button>
    </form>
  </main>
</body>
</html>
