$(function() {
    let isRegister = false;

    $(document).on('click', '#toggle-auth', function(e) {
        e.preventDefault();
        isRegister = !isRegister;

        $('.auth-form-content').fadeOut(180, function() {
            if (isRegister) {
                $('#form-title').text('Регистрация');
                $('#submit-btn').text('Создать аккаунт');
                $('#switch-text').text('Уже есть аккаунт?');
                $('#toggle-auth').text('Войти');
                $('.register-only').show().prop('required', true);
            } else {
                $('#form-title').text('Вход в аккаунт');
                $('#submit-btn').text('Войти');
                $('#switch-text').text('Нет аккаунта?');
                $('#toggle-auth').text('Создайте новый!');
                $('.register-only').hide().prop('required', false).val('');
            }

            $(this).fadeIn(220);
        });
    });
    if (location.pathname === '/register') $('#toggle-auth').trigger('click');
    $('#auth-form').on('submit', async function(e) {
        e.preventDefault();
        const login=this.login.value, password=this.password.value;
        if (isRegister && password !== $('#confirm-password').val()) { $('#message').text('Пароли не совпадают'); return; }
        $('#submit-btn').prop('disabled',true);
        try { await api('UserApi/'+(isRegister?'register':'login'),'POST',{login,password}); location.href='/'; }
        catch(error) { $('#message').text(error.message); }
        finally { $('#submit-btn').prop('disabled',false); }
    });
});
