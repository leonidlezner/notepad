<?php use Notebook\View; ?>
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><title>Log in</title></head>
<body>
  <h1>Log in</h1>
  <form method="post">
    <?php if ($error): ?><p class="error"><?= View::e($error) ?></p><?php endif; ?>
    <input type="hidden" name="csrf_token" value="<?= View::e($csrf) ?>">
    <input type="hidden" name="next" value="<?= View::e($next) ?>">
    <p><label for="id_username">Username:</label> <input id="id_username" name="username" type="text" autocomplete="username" autofocus required></p>
    <p><label for="id_password">Password:</label> <input id="id_password" name="password" type="password" autocomplete="current-password" required></p>
    <button type="submit">Log in</button>
  </form>
</body>
</html>
