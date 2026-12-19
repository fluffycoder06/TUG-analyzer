$(async function() {
    const message = text => $('#message').text(text);

    let selectedId;
    let statistics = {durations: [], longest_phases: []};
    const seconds = value => Number(value).toFixed(2) + ' с';
    let attemptRequest = 0, plotRequest = 0;
    
    function hidePlot() {
        ++plotRequest;
        $('#plot').off('load error').prop('hidden', true).removeAttr('src');
        $('#plot-loading').remove();
    }

    function showPlot() {
        hidePlot();
        
        if (selectedId == null)
            return;
        
        const request = plotRequest;
        const url = `/api/TugApi/${selectedId}/plot?sensor=${$('#sensor').val()}`;
        const image = new Image();
        
        $('<p id="plot-loading">').text('График загружается…').insertBefore('#plot');
        
        image.onload = () => {
            if (request !== plotRequest) return;
            $('#plot').attr('src', image.src).prop('hidden', false);
            $('#plot-loading').remove();
        };
        
        image.onerror = () => {
            if (request !== plotRequest) return;
            $('#plot-loading').text('Не удалось построить график.');
        };
        image.src = url;
    }

    async function openAttempt(id, number) {
        
        const request = ++attemptRequest;
        selectedId = null;
        
        hidePlot();
        
        $('#detail').prop('hidden', true);
        
        try {

            const data = await api('TugApi/'+id);
            if (request !== attemptRequest)
                return;
            
            selectedId = id;
            $('#attempt-title').text(`Попытка ${number}`);
            
            const longest = statistics.longest_phases.filter(
                p => Number(p.tug_id) === Number(id)
            );
            
            $('#longest-phase').text(
                longest.length
                ? 'Наиболее длительные фазы: ' + longest.map(p => `${p.phase_name} (${seconds(p.duration_secs)})`).join(', ')
                : 'Нет данных о длительности фаз'
            );
            $('#phases').empty(); $('#stats').empty();
            
            data.phases.forEach(p=> $('<p>').text(`${p.phase_name}: ${Number(p.duration_secs).toFixed(2)} с`).appendTo('#phases'));
            
            Object.entries(data.stats || {}).filter(([k]) => k.startsWith('linear_') || k.startsWith('angular_')).forEach(([k,v]) => $('<p>').text(`${k}: ${v ?? '—'}`).appendTo('#stats'));
            
            $('#detail').prop('hidden',false);
            showPlot();

        } catch(e) { if (request === attemptRequest) message(e.message); }
    }

    function showArchive(rows, button) {
        
        ++attemptRequest;
        selectedId = null;
        
        hidePlot();
        
        $('#archives button').removeClass('active');
        button.addClass('active');
        
        $('#archive-title').text(rows[0].source_file_name);
        $('#attempts').empty();
        $('#detail').prop('hidden', true);
        
        rows.forEach((row, i)=> {

            const item = $('<div class="record">').appendTo('#attempts');
            const duration = statistics.durations.find(d => Number(d.id) === Number(row.id));
            let comparison = '';
            
            if (duration && duration.avg_duration_secs != null && duration.total_duration_secs != null) {
                const delta = Number(duration.total_duration_secs) - Number(duration.avg_duration_secs);
                comparison = `; отклонение от среднего: ${delta > 0 ? '+' : ''}${seconds(delta)}`;
            }
            
            $('<span>').text(`Попытка ${i+1} — ${row.total_duration_secs ?? '—'} с (${row.status})${comparison}`).appendTo(item);
            
            $('<button class="custom-button">')
                .text('Открыть')
                .prop('disabled', row.status !== 'completed')
                .on('click',
                    () => openAttempt(row.id, i + 1)
                )
                .appendTo(item);
        });
    }

    try {

        const user = await api('UserApi');
        
        $('#account').on('click', () => location.href = user ? '/settings' : '/login');
        
        if (!user) {
            $('#welcome').prop('hidden',false);
            return;
        }
        
        $('.nav').prop('hidden', false);
        $('#account').text('Аккаунт');
        
        $('.nav-link').filter(function() {
            return $(this).attr('href') === location.pathname;
        }).addClass('active');
        
        if (location.pathname === '/upload') {
            $('#upload').prop('hidden', false);
        }
        else if (location.pathname === '/settings') {
            $('#settings').prop('hidden', false);
            $('#login').text(user.login);
        }
        else {

            $('#results').prop('hidden', false);
            const rows = await api('TugApi');
            const groups = new Map();
            statistics = await api('TugApi/statistics');
            const average = statistics.durations[0]?.avg_duration_secs;
            
            $('#average-duration').text(
                average == null
                ? 'Нет завершённых попыток для сравнения'
                : `Среднее время всех завершённых попыток аккаунта: ${seconds(average)}`).prop('hidden', false
            );

            rows.forEach(row => {
                if (!groups.has(row.archive_key)) {
                    groups.set(row.archive_key, []);
                }
                groups.get(row.archive_key).push(row);
            });

            groups.forEach(group => {

                const item = $('<div class="archive-item">').appendTo('#archives');

                const b = $('<button class="archive-open">')
                    .text(`${group[0].source_file_name} (${group.length})`)
                    .appendTo(item);

                b.on('click', () => showArchive(group, b));

                const del = $('<button class="archive-delete">')
                    .text('×')
                    .attr('title', 'Удалить архив')
                    .attr('aria-label', 'Удалить архив')
                    .appendTo(item);

                del.on('click', async function() {
                    if (!confirm('Удалить архив и все его результаты?')) {
                        return;
                    }

                    del.prop('disabled', true);

                    try {
                        const result = await api(
                            'TugApi/' + group[0].archive_key,
                            'DELETE'
                        );

                        if (!result.files_deleted) {
                            alert('Записи удалены, но не все файлы удалось удалить.');
                        }

                        location.reload();

                    } catch (e) {
                        message(e.message);
                        del.prop('disabled', false);
                    }
                });
            });
            

            if (rows.length) {
                $('#archives .archive-open').first().trigger('click');
            } else {
                $('#archive-title').text('Пока нет результатов');
            }
        }
    } 
    catch(e) {
        message(e.message);
    }
    
    $('#sensor').on('change', showPlot);
    $('#drop').on('dragover', e => e.preventDefault()).on('drop', function(e) {
        e.preventDefault();
        const files = e.originalEvent.dataTransfer.files;
        
        if (files.length) {
            this.querySelector('input').files = files;
        }
    });

    $('#upload-form').on('submit', async function(e) {

        e.preventDefault();
        const b = $(this).find('button').prop('disabled', true);
        message('Выполняется анализ…');
        
        try {
            await api('TugApi','POST', new FormData(this));
            location.href = '/';
        } catch(e) {
            message(e.message);
        } finally {
            b.prop('disabled', false);
        }
    });
    
    $('#password-form').on('submit', async function(e) {
        e.preventDefault();
        
        if (this.password.value !== this.confirm.value)
            return message('Пароли не совпадают');
        
        try {
            await api('UserApi','PUT', {
                current: this.current.value,
                password: this.password.value
            });
            
            this.reset();
            message('Пароль изменён');
        }
        catch(e) {
            message(e.message);
        }
    });
    
    $('#delete-account').on('click', async function() {
        
        if(!confirm('Удалить аккаунт и все его результаты без возможности восстановления?')) {
            return;
        }
        
        const password = prompt('Введите текущий пароль для удаления аккаунта');
        
        if (password === null) {
            return;
        }

        $(this).prop('disabled', true);
        
        try {
            await api('UserApi', 'DELETE', {password});
            location.href = '/';
        }
        catch(e) {
            message(e.message);
            $(this).prop('disabled', false);
        }
    });

    $('#logout').on('click', async() => {
        try {
            await api('UserApi/logout','POST');
            location.href = '/';
        }
        catch(e) {
            message(e.message);
        }
    });

});
