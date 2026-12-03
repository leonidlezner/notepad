ALTER TABLE login_attempts
  ADD KEY login_attempts_time (attempted_at),
  ADD KEY login_attempts_ip_time (ip, attempted_at);
