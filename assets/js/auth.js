document.addEventListener('DOMContentLoaded', () => {
    // Password visibility toggle buttons
    document.querySelectorAll('[data-toggle-password]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const targetId = btn.getAttribute('data-toggle-password');
            const input = targetId ? document.getElementById(targetId) : null;
            if (!input) return;

            const isPassword = input.getAttribute('type') === 'password';
            input.setAttribute('type', isPassword ? 'text' : 'password');

            const icon = btn.querySelector('i');
            if (icon) {
                icon.classList.toggle('fa-eye', !isPassword);
                icon.classList.toggle('fa-eye-slash', isPassword);
            }
        });
    });

    // Live password strength feedback on registration form
    const passwordInput = document.getElementById('reg_password');
    const confirmInput = document.getElementById('reg_confirm_password');
    const meterBar = document.getElementById('passwordStrengthBar');
    const meterLabel = document.getElementById('passwordStrengthLabel');
    const matchHint = document.getElementById('passwordMatchHint');

    if (passwordInput && meterBar && meterLabel) {
        passwordInput.addEventListener('input', () => {
            const val = passwordInput.value;
            let score = 0;
            if (val.length >= 8) score += 1;
            if (/[A-Za-z]/.test(val) && /\d/.test(val)) score += 1;
            if (/[A-Z]/.test(val) && /[^A-Za-z0-9]/.test(val)) score += 1;

            if (val.length === 0) {
                meterBar.style.width = '0%';
                meterBar.style.backgroundColor = '#E2E8F0';
                meterLabel.textContent = 'At least 8 characters with letters & numbers';
            } else if (score <= 1) {
                meterBar.style.width = '33%';
                meterBar.style.backgroundColor = '#F43F5E';
                meterLabel.textContent = 'Weak — add letters, numbers, and 8+ characters';
            } else if (score === 2) {
                meterBar.style.width = '66%';
                meterBar.style.backgroundColor = '#F59E0B';
                meterLabel.textContent = 'Good — meets security requirements';
            } else {
                meterBar.style.width = '100%';
                meterBar.style.backgroundColor = '#10B981';
                meterLabel.textContent = 'Strong password';
            }
        });
    }

    if (passwordInput && confirmInput && matchHint) {
        const updateMatch = () => {
            if (!confirmInput.value) {
                matchHint.textContent = '';
                return;
            }
            if (passwordInput.value === confirmInput.value) {
                matchHint.textContent = 'Passwords match';
                matchHint.className = 'form-text text-success fw-medium';
            } else {
                matchHint.textContent = 'Passwords do not match yet';
                matchHint.className = 'form-text text-danger fw-medium';
            }
        };
        confirmInput.addEventListener('input', updateMatch);
        passwordInput.addEventListener('input', updateMatch);
    }

    // Prevent double-submit on auth forms
    document.querySelectorAll('form[data-auth-form]').forEach((form) => {
        form.addEventListener('submit', () => {
            const submitBtn = form.querySelector('button[type="submit"]');
            if (submitBtn) {
                submitBtn.setAttribute('disabled', 'disabled');
                submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Please wait...';
            }
        });
    });
});
