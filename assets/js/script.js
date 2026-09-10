document.addEventListener('DOMContentLoaded', () => {
    // Tema gelap permanen — tidak ada toggle

    // ══════════════════════════════════════════
    // 2. Mobile Sidebar Toggle
    // ══════════════════════════════════════════
    const menuToggleBtn = document.getElementById('menuToggleBtn');
    const sidebar = document.querySelector('.sidebar');

    if (menuToggleBtn && sidebar) {
        const mainContent = document.querySelector('.main-content');
        let resizeTimeout;

        function recalcLayout() {
            if (mainContent) {
                mainContent.style.removeProperty('margin-left');
                mainContent.style.removeProperty('width');
                mainContent.style.removeProperty('padding');
            }
            if (window.innerWidth > 768) {
                sidebar.classList.remove('show');
            }
            if (typeof Chart !== 'undefined') {
                Chart.helpers.each(Chart.instances, i => i.resize());
            }
        }

        window.addEventListener('resize', () => {
            clearTimeout(resizeTimeout);
            resizeTimeout = setTimeout(recalcLayout, 100);
        });

        menuToggleBtn.addEventListener('click', e => {
            e.stopPropagation();
            sidebar.classList.toggle('show');
        });

        document.addEventListener('click', e => {
            if (sidebar.classList.contains('show') && !sidebar.contains(e.target) && e.target !== menuToggleBtn) {
                sidebar.classList.remove('show');
            }
        });
    }

    // ══════════════════════════════════════════
    // 3. File Upload Label Feedback
    // ══════════════════════════════════════════
    const fileInput = document.querySelector('.file-upload-input');
    const fileLabel = document.querySelector('.file-upload-btn span');
    if (fileInput && fileLabel) {
        fileInput.addEventListener('change', e => {
            fileLabel.textContent = e.target.files[0] ? e.target.files[0].name : 'Pilih Foto Profil';
        });
    }

    // ══════════════════════════════════════════
    // 4. Task Completion Toggle (AJAX, tanpa reload)
    // ══════════════════════════════════════════
    bindTaskCheckboxes();

    function bindTaskCheckboxes() {
        document.querySelectorAll('.task-checkbox').forEach(cb => {
            // Hindari double-binding
            if (cb.dataset.bound) return;
            cb.dataset.bound = '1';

            cb.addEventListener('change', function () {
                const taskId   = this.getAttribute('data-id');
                const taskItem = this.closest('.task-item');
                this.disabled  = true;
                
                // Add smooth simple animation for task completion/uncompletion
                taskItem.style.transition = "transform 0.4s ease, opacity 0.4s ease";
                if (this.checked) {
                    taskItem.style.transform = "translateY(30px) scale(0.95)";
                    taskItem.style.opacity = "0";
                } else {
                    taskItem.style.transform = "translateY(-30px) scale(0.95)";
                    taskItem.style.opacity = "0";
                }

                setTimeout(() => {
                    fetch(`edit_task.php?toggle_id=${taskId}`, {
                        headers: { 'X-Requested-With': 'XMLHttpRequest' }
                    })
                    .then(() => {
                        // Reload task list via AJAX (filter/search tetap dipertahankan)
                        reloadTaskList(true);
                    })
                    .catch(() => {
                        showTaskToast('Gagal mengubah status tugas', 'error');
                        this.disabled = false;
                        this.checked = !this.checked;
                        taskItem.style.transform = "none";
                        taskItem.style.opacity = "1";
                    });
                }, 400);
            });
        });
    }

    // ══════════════════════════════════════════
    // 4b. Filter Pills + Search — AJAX, scroll position tetap
    // ══════════════════════════════════════════
    const filterPills      = document.querySelectorAll('.filter-pill');
    const searchInputEl    = document.getElementById('searchInput');
    const tasksListEl      = document.getElementById('tasksList');

    let currentFilter = (document.querySelector('.filter-pill.active') || {}).dataset?.filter || 'all';
    let currentSearch = searchInputEl ? searchInputEl.value.trim() : '';
    window._currentTasksRaw = []; // untuk PDF export

    function reloadTaskList(showLoading = true) {
        if (!tasksListEl) return;

        if (showLoading) {
            tasksListEl.style.opacity = '0.5';
            tasksListEl.style.pointerEvents = 'none';
        }

        const params = new URLSearchParams();
        if (currentFilter && currentFilter !== 'all') params.set('filter', currentFilter);
        if (currentSearch) params.set('q', currentSearch);

        // Update URL tanpa reload — wrapped try/catch untuk kompatibilitas shared hosting
        try {
            const newUrl = 'dashboard.php' + (params.toString() ? '?' + params.toString() : '');
            window.history.replaceState({}, '', newUrl);
        } catch(e) { /* shared hosting mungkin memblokir History API */ }

        fetch('get_tasks.php?' + params.toString())
            .then(r => r.json())
            .then(res => {
                if (!res.ok) {
                    showTaskToast('Gagal memuat tugas', 'error');
                    return;
                }

                // Render ulang daftar tugas
                tasksListEl.innerHTML = res.html;
                bindTaskCheckboxes(); // re-bind checkbox baru

                // Update stat cards
                updateStatCards(res.stats);

                // Update activity logs if returned
                if (res.activity_logs_html) {
                    const activityFeed = document.getElementById('activityFeed');
                    if (activityFeed) {
                        activityFeed.innerHTML = res.activity_logs_html;
                    }
                }

                // Simpan data mentah untuk PDF export
                window._currentTasksRaw = res.tasks_raw;
            })
            .catch(() => {
                showTaskToast('Terjadi kesalahan jaringan', 'error');
            })
            .finally(() => {
                tasksListEl.style.opacity = '1';
                tasksListEl.style.pointerEvents = '';
            });
    }

    function updateStatCards(stats) {
        const statCards = document.querySelectorAll('.stat-card .stat-details h3');
        if (statCards.length >= 4) {
            statCards[0].textContent = stats.total;
            statCards[1].textContent = stats.completed;
            statCards[2].textContent = stats.pending;
            statCards[3].textContent = stats.overdue;
        }

        // Update progress bar
        const progressFill = document.querySelector('.progress-bar-fill');
        const progressLabel = document.querySelector('.progress-header strong');
        const progressText = document.querySelector('.progress-card p');
        if (progressFill) progressFill.style.width = stats.completion_rate + '%';
        if (progressLabel) progressLabel.textContent = stats.completion_rate + '% Selesai';
        if (progressText) {
            progressText.innerHTML = `Total <strong>${stats.completed}</strong> dari <strong>${stats.total}</strong> tugas berhasil diselesaikan.`;
        }

        // Update doughnut & priority chart kalau ada (re-render data)
        if (window.statusChartInstance) {
            window.statusChartInstance.data.datasets[0].data = [stats.completed, stats.pending];
            window.statusChartInstance.update();
        }

        // Update weekly chart
        if (window.weeklyChartInstance && stats.weekly_data) {
            window.weeklyChartInstance.data.datasets[0].data = stats.weekly_data;
            
            // Update yMax dynamically if the new max exceeds current max
            const maxData = Math.max(...stats.weekly_data);
            const currentMax = window.weeklyChartInstance.options.scales.y.suggestedMax;
            if (maxData >= currentMax) {
                window.weeklyChartInstance.options.scales.y.suggestedMax = maxData + 1;
            }
            
            window.weeklyChartInstance.update();
        }
    }

    function showTaskToast(msg, type = 'success') {
        let toast = document.getElementById('taskToast');
        if (!toast) {
            toast = document.createElement('div');
            toast.id = 'taskToast';
            toast.style.cssText = `
                position:fixed;bottom:1.5rem;right:1.5rem;
                background:var(--bg-sidebar);color:#fff;
                padding:.75rem 1.25rem;border-radius:.75rem;
                font-size:.875rem;box-shadow:var(--shadow-lg);
                z-index:9999;display:flex;align-items:center;gap:.6rem;
                opacity:0;transform:translateY(10px);
                transition:all .3s ease;pointer-events:none;
            `;
            document.body.appendChild(toast);
        }
        toast.innerHTML = `<i class="fa-solid fa-circle-${type === 'success' ? 'check' : 'exclamation'}"
                               style="color:${type === 'success' ? 'var(--success)' : 'var(--danger)'};"></i> ${msg}`;
        toast.style.opacity = '1';
        toast.style.transform = 'translateY(0)';
        clearTimeout(toast._timer);
        toast._timer = setTimeout(() => {
            toast.style.opacity = '0';
            toast.style.transform = 'translateY(10px)';
        }, 2500);
    }

    filterPills.forEach(pill => {
        pill.addEventListener('click', () => {
            filterPills.forEach(p => p.classList.remove('active'));
            pill.classList.add('active');
            currentFilter = pill.getAttribute('data-filter');
            reloadTaskList();
        });
    });

    if (searchInputEl) {
        let searchDebounce;
        searchInputEl.addEventListener('keydown', e => {
            if (e.key === 'Enter') {
                e.preventDefault();
                currentSearch = searchInputEl.value.trim();
                reloadTaskList();
            }
        });
        searchInputEl.addEventListener('input', () => {
            clearTimeout(searchDebounce);
            searchDebounce = setTimeout(() => {
                currentSearch = searchInputEl.value.trim();
                reloadTaskList();
            }, 500);
        });
    }

    // ══════════════════════════════════════════
    // 5. Chart.js — Status Doughnut
    // ══════════════════════════════════════════
    const statusChartCanvas = document.getElementById('statusChart');
    if (statusChartCanvas && typeof Chart !== 'undefined') {
        const completed = parseInt(statusChartCanvas.getAttribute('data-completed') || 0);
        const pending   = parseInt(statusChartCanvas.getAttribute('data-pending')   || 0);
        const locale    = navigator.language || 'id-ID';
        const isId      = locale.startsWith('id') || locale.startsWith('ms');

        window.statusChartInstance = new Chart(statusChartCanvas, {
            type: 'doughnut',
            data: {
                labels: [isId ? 'Selesai' : 'Completed', isId ? 'Belum Selesai' : 'Pending'],
                datasets: [{
                    data: [completed, pending],
                    backgroundColor: ['#10b981', '#f59e0b'],
                    borderWidth: 0
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        position: 'bottom',
                        labels: { color: getComputedStyle(document.body).getPropertyValue('--text-primary').trim() }
                    }
                },
                cutout: '70%'
            }
        });
    }

    // ── Chart.js — Priority Bar ──
    const priorityChartCanvas = document.getElementById('priorityChart');
    if (priorityChartCanvas && typeof Chart !== 'undefined') {
        const low    = parseInt(priorityChartCanvas.getAttribute('data-low')    || 0);
        const medium = parseInt(priorityChartCanvas.getAttribute('data-medium') || 0);
        const high   = parseInt(priorityChartCanvas.getAttribute('data-high')   || 0);
        const locale2 = navigator.language || 'id-ID';
        const isId2   = locale2.startsWith('id') || locale2.startsWith('ms');

        new Chart(priorityChartCanvas, {
            type: 'bar',
            data: {
                labels: ['Low', 'Medium', 'High'],
                datasets: [{
                    label: isId2 ? 'Jumlah Tugas' : 'Number of Tasks',
                    data: [low, medium, high],
                    backgroundColor: ['#10b981', '#f59e0b', '#ef4444'],
                    borderRadius: 6
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                scales: {
                    y: {
                        beginAtZero: true,
                        ticks: { precision: 0, color: getComputedStyle(document.body).getPropertyValue('--text-secondary').trim() },
                        grid:  { color: getComputedStyle(document.body).getPropertyValue('--border-color').trim() }
                    },
                    x: {
                        ticks: { color: getComputedStyle(document.body).getPropertyValue('--text-secondary').trim() },
                        grid:  { display: false }
                    }
                },
                plugins: { legend: { display: false } }
            }
        });
    }

    // ══════════════════════════════════════════
    // 6. Near-Deadline Desktop Notifications
    // ══════════════════════════════════════════
    const deadlineAlerts = document.querySelectorAll('.deadline-alert');
    if (deadlineAlerts.length > 0 && Notification.permission !== 'granted' && Notification.permission !== 'denied') {
        Notification.requestPermission();
    }
    if (Notification.permission === 'granted' && deadlineAlerts.length > 0) {
        deadlineAlerts.forEach((alert, index) => {
            setTimeout(() => {
                const text = alert.querySelector('span')?.textContent.trim();
                if (text) new Notification('Peringatan Deadline!', { body: text });
            }, index * 1000);
        });
    }

    // ══════════════════════════════════════════
    // 7. Group Task Modal — Member Picker
    //    Hanya tampilkan teman yang sudah connected
    // ══════════════════════════════════════════
    const modalMemberInput       = document.getElementById('modalMemberInput');
    const modalMemberSuggestions = document.getElementById('modalMemberSuggestions');
    const modalMemberTags        = document.getElementById('modalMemberTags');

    if (modalMemberInput && modalMemberSuggestions && modalMemberTags) {

        // Ambil daftar teman dari PHP (hanya accepted friends)
        const friendsList = Array.isArray(window.modalFriends) ? window.modalFriends : [];

        modalMemberInput.addEventListener('input', function () {
            const q = this.value.trim().toLowerCase();
            modalMemberSuggestions.innerHTML = '';
            modalMemberSuggestions.style.display = 'none';

            // Jika kosong: tampilkan semua teman yang belum ditambahkan
            const addedIds = getAddedMemberIds();

            const matches = friendsList.filter(f =>
                (q === '' || f.username.toLowerCase().includes(q)) &&
                !addedIds.includes(parseInt(f.id))
            );

            if (!matches.length) {
                // Tampilkan pesan kosong
                const li = document.createElement('li');
                li.textContent = friendsList.length === 0
                    ? 'Belum ada teman yang terhubung'
                    : 'Tidak ada teman dengan nama itu';
                li.style.cssText = 'padding:.6rem 1rem;font-size:.85rem;color:var(--text-secondary);';
                modalMemberSuggestions.appendChild(li);
                modalMemberSuggestions.style.display = 'block';
                return;
            }

            matches.forEach(friend => {
                const li = document.createElement('li');

                // Avatar inisial
                const initial = friend.username.charAt(0).toUpperCase();
                const colors  = ['#8f5fe8','#10b981','#f59e0b','#ef4444','#3b82f6','#ec4899','#06b6d4','#84cc16'];
                const color   = colors[friend.username.charCodeAt(0) % colors.length];

                li.innerHTML = `
                    <span style="
                        width:28px;height:28px;border-radius:50%;
                        background:${color};color:#fff;
                        display:inline-flex;align-items:center;justify-content:center;
                        font-size:.75rem;font-weight:700;flex-shrink:0;
                    ">${initial}</span>
                    <span style="font-weight:500;">${friend.username}</span>
                `;
                li.style.cssText = `
                    padding:.55rem 1rem;
                    cursor:pointer;
                    font-size:.875rem;
                    border-bottom:1px solid var(--border-color);
                    display:flex;align-items:center;gap:.6rem;
                    transition:background .15s;
                `;

                li.addEventListener('mouseenter', () => li.style.background = 'var(--primary-light)');
                li.addEventListener('mouseleave', () => li.style.background = '');
                li.addEventListener('mousedown',  e => e.preventDefault()); // cegah blur dulu
                li.addEventListener('click', () => addModalMember(friend));

                modalMemberSuggestions.appendChild(li);
            });

            modalMemberSuggestions.style.display = 'block';
        });

        // Klik di luar → tutup dropdown
        document.addEventListener('click', e => {
            if (!modalMemberSuggestions.contains(e.target) && e.target !== modalMemberInput) {
                modalMemberSuggestions.style.display = 'none';
            }
        });

        // Klik pada input → langsung tampilkan semua teman
        modalMemberInput.addEventListener('focus', function () {
            this.dispatchEvent(new Event('input'));
        });
    }

    // ══════════════════════════════════════════
    // Modal open/close
    // ══════════════════════════════════════════
    window.openModal = function (id) {
        const modal = document.getElementById(id);
        if (modal) {
            modal.style.display = 'flex';
            document.body.style.overflow = 'hidden';
            // Reset scope ke belum dipilih setiap kali modal dibuka
            if (id === 'add_task_modal') resetModalScope();
        }
    };

    window.closeModal = function (id) {
        const modal = document.getElementById(id);
        if (!modal) return;
        modal.style.display = 'none';
        document.body.style.overflow = '';
    };

    window.addEventListener('click', e => {
        document.querySelectorAll('.modal').forEach(modal => {
            if (e.target === modal) {
                modal.style.display = 'none';
                document.body.style.overflow = '';
            }
        });
    });

}); // ── end DOMContentLoaded ──


// ══════════════════════════════════════════
// Helper: ambil ID anggota yang sudah ditambahkan
// ══════════════════════════════════════════
function getAddedMemberIds() {
    return [...document.querySelectorAll('#modalMemberTags .member-tag')]
        .map(tag => parseInt(tag.dataset.id));
}

// ══════════════════════════════════════════
// Tambah anggota ke modal (dipanggil dari listener & dari luar)
// ══════════════════════════════════════════
function addModalMember(friend) {
    const modalMemberTags        = document.getElementById('modalMemberTags');
    const modalMemberInput       = document.getElementById('modalMemberInput');
    const modalMemberSuggestions = document.getElementById('modalMemberSuggestions');
    if (!modalMemberTags) return;

    // Cegah duplikat
    if (getAddedMemberIds().includes(parseInt(friend.id))) return;

    const colors  = ['#8f5fe8','#10b981','#f59e0b','#ef4444','#3b82f6','#ec4899','#06b6d4','#84cc16'];
    const color   = colors[friend.username.charCodeAt(0) % colors.length];
    const initial = friend.username.charAt(0).toUpperCase();

    // Tag pill
    const tag = document.createElement('span');
    tag.className  = 'member-tag';
    tag.dataset.id = friend.id;
    tag.style.cssText = `
        display:inline-flex;align-items:center;gap:.35rem;
        background:var(--primary-light);color:var(--primary);
        border:1px solid var(--primary);
        border-radius:999px;
        padding:.25rem .55rem .25rem .35rem;
        font-size:.8rem;font-weight:600;margin:.2rem;
    `;
    tag.innerHTML = `
        <span style="
            width:20px;height:20px;border-radius:50%;
            background:${color};color:#fff;
            display:inline-flex;align-items:center;justify-content:center;
            font-size:.65rem;font-weight:700;flex-shrink:0;
        ">${initial}</span>
        ${friend.username}
        <button type="button"
            onclick="removeModalMember(${friend.id})"
            style="background:none;border:none;cursor:pointer;color:var(--primary);font-size:.75rem;line-height:1;padding:0;margin-left:.1rem;">
            <i class="fa-solid fa-xmark"></i>
        </button>
    `;
    modalMemberTags.appendChild(tag);

    // Hidden input untuk form POST
    const hiddenInput = document.createElement('input');
    hiddenInput.type  = 'hidden';
    hiddenInput.name  = 'member_ids[]';
    hiddenInput.value = friend.id;
    hiddenInput.id    = `modal_hid_${friend.id}`;
    modalMemberTags.appendChild(hiddenInput);

    // Reset input & tutup dropdown
    if (modalMemberInput)       modalMemberInput.value = '';
    if (modalMemberSuggestions) modalMemberSuggestions.style.display = 'none';

    // Re-focus input supaya bisa langsung tambah lagi
    if (modalMemberInput) modalMemberInput.focus();
}

// ══════════════════════════════════════════
// Hapus anggota dari modal
// ══════════════════════════════════════════
function removeModalMember(id) {
    const tag    = document.querySelector(`.member-tag[data-id="${id}"]`);
    const hidden = document.getElementById(`modal_hid_${id}`);
    if (tag)    tag.remove();
    if (hidden) hidden.remove();
}

// ══════════════════════════════════════════
// Scope switcher (Pribadi / Kelompok)
// Tombol submit di-enable hanya setelah scope dipilih
// ══════════════════════════════════════════
function setModalScope(scope) {
    const scopeInput    = document.getElementById('modalScopeInput');
    const memberSection = document.getElementById('modalMemberSection');
    const submitBtn     = document.getElementById('modalSubmitBtn');
    const scopeHint     = document.getElementById('modalScopeHint');

    if (scopeInput) scopeInput.value = scope;

    document.querySelectorAll('.scope-btn').forEach(btn => {
        const isActive = btn.dataset.scope === scope;
        btn.style.borderColor = isActive ? 'var(--primary)'      : 'var(--border-color)';
        btn.style.background  = isActive ? 'var(--primary-light)': 'var(--bg-primary)';
        btn.style.color       = isActive ? 'var(--primary)'      : 'var(--text-secondary)';
    });

    if (memberSection) {
        memberSection.style.display = scope === 'group' ? 'block' : 'none';
    }

    // Enable tombol submit & sembunyikan hint
    if (submitBtn) {
        submitBtn.disabled = false;
        submitBtn.style.opacity = '1';
        submitBtn.style.cursor  = 'pointer';
    }
    if (scopeHint) scopeHint.style.display = 'none';
}

// Reset modal scope ke state awal (belum dipilih)
function resetModalScope() {
    const scopeInput = document.getElementById('modalScopeInput');
    const submitBtn  = document.getElementById('modalSubmitBtn');
    const scopeHint  = document.getElementById('modalScopeHint');
    const memberSection = document.getElementById('modalMemberSection');
    const memberTags    = document.getElementById('modalMemberTags');
    const memberInput   = document.getElementById('modalMemberInput');

    if (scopeInput) scopeInput.value = '';

    // Reset semua scope-btn ke tidak aktif
    document.querySelectorAll('.scope-btn').forEach(btn => {
        btn.style.borderColor = 'var(--border-color)';
        btn.style.background  = 'var(--bg-primary)';
        btn.style.color       = 'var(--text-secondary)';
    });

    // Sembunyikan section anggota & bersihkan tags
    if (memberSection) memberSection.style.display = 'none';
    if (memberTags)    memberTags.innerHTML = '';
    if (memberInput)   memberInput.value = '';

    // Disable tombol submit & tampilkan hint
    if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.style.opacity = '0.5';
        submitBtn.style.cursor  = 'not-allowed';
    }
    if (scopeHint) scopeHint.style.display = 'flex';
}

// ══════════════════════════════════════════
// Export PDF
// ══════════════════════════════════════════
function exportTasksToPDF(tasksData, username) {
    // Pakai data hasil filter terbaru jika ada (dari AJAX reload), fallback ke data awal
    const dataToExport = (window._currentTasksRaw && window._currentTasksRaw.length >= 0)
        ? window._currentTasksRaw
        : tasksData;

    if (!window.jspdf || !dataToExport || dataToExport.length === 0) {
        alert('Tidak ada tugas untuk diexport atau pustaka PDF belum dimuat.');
        return;
    }

    const { jsPDF } = window.jspdf;
    const doc = new jsPDF();

    doc.setFont("Helvetica", "bold");
    doc.setFontSize(20);
    doc.setTextColor(143, 95, 232);
    doc.text("Daftar Tugas To-Do List", 14, 20);

    doc.setFontSize(10);
    doc.setFont("Helvetica", "normal");
    doc.setTextColor(100);
    doc.text(`Pengguna: ${username}`, 14, 27);
    doc.text(`Tanggal Ekspor: ${new Date().toLocaleString('id-ID')}`, 14, 32);

    const tableColumn = ["No", "Judul Tugas", "Kategori", "Prioritas", "Deadline", "Status"];
    const tableRows   = dataToExport.map((task, idx) => [
        idx + 1,
        task.title,
        task.category || 'General',
        task.priority,
        task.deadline ? new Date(task.deadline).toLocaleString('id-ID') : '-',
        task.status === 'Completed' ? 'Selesai' : 'Belum Selesai'
    ]);

    doc.autoTable({
        startY: 38,
        head: [tableColumn],
        body: tableRows,
        theme: 'striped',
        headStyles: { fillColor: [143, 95, 232] },
        styles: { fontSize: 9 },
        columnStyles: { 0: { cellWidth: 10 }, 4: { cellWidth: 40 } }
    });

    doc.save(`Todo-List-Export-${username}.pdf`);
}