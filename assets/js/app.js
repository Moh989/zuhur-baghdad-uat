(function () {
    "use strict";

    const $ = (selector, root = document) => root.querySelector(selector);
    const $$ = (selector, root = document) => Array.from(root.querySelectorAll(selector));

    let printInProgress = false;
    let printReleaseTimer = null;
    let hiddenPrintControls = [];

    const hidePrintControls = () => {
        if (hiddenPrintControls.length > 0) return;
        hiddenPrintControls = $$(".no-print, .print-page .form-actions, .print-page button, .print-page .btn")
            .filter((element, index, elements) => elements.indexOf(element) === index && !element.hidden);
        hiddenPrintControls.forEach((element) => {
            element.hidden = true;
        });
    };

    const restorePrintControls = () => {
        hiddenPrintControls.forEach((element) => {
            element.hidden = false;
        });
        hiddenPrintControls = [];
    };

    const nativePrint = () => {
        if (printInProgress) return false;
        printInProgress = true;
        hidePrintControls();

        const printWhenReady = () => {
            window.requestAnimationFrame(() => {
                window.setTimeout(() => {
                    window.print();
                    // Safari does not always emit afterprint, so never leave the command locked.
                    window.clearTimeout(printReleaseTimer);
                    printReleaseTimer = window.setTimeout(() => {
                        printInProgress = false;
                        restorePrintControls();
                    }, 1800);
                }, 80);
            });
        };

        if (document.fonts?.ready) {
            document.fonts.ready.then(printWhenReady).catch(printWhenReady);
        } else {
            printWhenReady();
        }

        return false;
    };

    // In a normal browser this opens the native dialog. The dedicated Windows
    // launcher starts Edge/Chrome with kiosk printing, so the same command prints
    // immediately through the computer's default printer and saved paper settings.
    window.zuhurPrint = nativePrint;
    window.zuhurDirectPrint = nativePrint;
    window.zuhurAutoPrint = nativePrint;

    window.addEventListener("afterprint", () => {
        window.clearTimeout(printReleaseTimer);
        restorePrintControls();
        window.setTimeout(() => {
            if (printInProgress) {
                printInProgress = false;
            }
        }, 0);
    });

    window.addEventListener("beforeprint", hidePrintControls);

    document.addEventListener("keydown", (event) => {
        const isPrintShortcut = (event.metaKey || event.ctrlKey) && event.key.toLowerCase() === "p";
        if (!isPrintShortcut || !document.querySelector(".print-page")) return;
        event.preventDefault();
        window.zuhurPrint();
    }, true);

    const sidebar = $("#sidebar");
    const sidebarToggle = $("[data-toggle-sidebar]");
    if (sidebar && sidebarToggle) {
        const isMobileSidebar = () => window.matchMedia("(max-width: 920px)").matches;
        const savedSidebar = localStorage.getItem("zuhurSidebarCollapsed");
        if (savedSidebar === "1" && !isMobileSidebar()) {
            document.body.classList.add("sidebar-collapsed");
        }

        sidebarToggle.addEventListener("click", () => {
            if (isMobileSidebar()) {
                sidebar.classList.toggle("open");
                return;
            }

            document.body.classList.toggle("sidebar-collapsed");
            localStorage.setItem("zuhurSidebarCollapsed", document.body.classList.contains("sidebar-collapsed") ? "1" : "0");
        });

        document.addEventListener("click", (event) => {
            if (!isMobileSidebar() || !sidebar.classList.contains("open")) return;
            if (sidebar.contains(event.target) || sidebarToggle.contains(event.target)) return;
            sidebar.classList.remove("open");
        });
    }

    $$("[data-dropdown-toggle]").forEach((button) => {
        button.addEventListener("click", (event) => {
            event.stopPropagation();
            const menu = button.closest("[data-dropdown]");
            const isOpen = menu?.classList.contains("active");
            $$("[data-dropdown].active").forEach((item) => {
                item.classList.remove("active");
                const activeToggle = item.querySelector("[data-dropdown-toggle]");
                if (activeToggle) activeToggle.setAttribute("aria-expanded", "false");
            });
            if (menu && !isOpen) {
                menu.classList.add("active");
                button.setAttribute("aria-expanded", "true");
            }
        });
    });

    $$("[data-dropdown]").forEach((menu) => {
        menu.addEventListener("click", (event) => event.stopPropagation());
    });

    document.addEventListener("click", () => {
        $$("[data-dropdown].active").forEach((item) => {
            item.classList.remove("active");
            const toggle = item.querySelector("[data-dropdown-toggle]");
            if (toggle) toggle.setAttribute("aria-expanded", "false");
        });

        $$("[data-row-menu][open]").forEach((menu) => menu.removeAttribute("open"));
    });

    $$("[data-row-menu]").forEach((menu) => {
        menu.addEventListener("click", (event) => event.stopPropagation());
    });

    const floatingActionMenus = $$("[data-floating-actions]");
    let activeFloatingActions = null;

    const closeFloatingActions = (except = null) => {
        floatingActionMenus.forEach((menu) => {
            if (menu === except) return;
            const trigger = $("[data-floating-actions-trigger]", menu);
            const panel = $("[data-floating-actions-panel]", menu);
            trigger?.setAttribute("aria-expanded", "false");
            menu.classList.remove("is-open");
            if (panel) {
                panel.hidden = true;
                panel.style.removeProperty("top");
                panel.style.removeProperty("left");
                panel.style.removeProperty("visibility");
            }
        });
        if (!except) activeFloatingActions = null;
    };

    const positionFloatingActions = (menu) => {
        const trigger = $("[data-floating-actions-trigger]", menu);
        const panel = $("[data-floating-actions-panel]", menu);
        if (!trigger || !panel) return;

        panel.hidden = false;
        panel.style.visibility = "hidden";
        const triggerBox = trigger.getBoundingClientRect();
        const panelWidth = panel.offsetWidth;
        const panelHeight = panel.offsetHeight;
        const viewportGap = 10;
        let left = triggerBox.right - panelWidth;
        let top = triggerBox.bottom + 8;

        left = Math.max(viewportGap, Math.min(left, window.innerWidth - panelWidth - viewportGap));
        if (top + panelHeight > window.innerHeight - viewportGap) {
            top = Math.max(viewportGap, triggerBox.top - panelHeight - 8);
        }

        panel.style.left = `${Math.round(left)}px`;
        panel.style.top = `${Math.round(top)}px`;
        panel.style.visibility = "visible";
    };

    floatingActionMenus.forEach((menu) => {
        const trigger = $("[data-floating-actions-trigger]", menu);
        const panel = $("[data-floating-actions-panel]", menu);

        trigger?.addEventListener("click", (event) => {
            event.stopPropagation();
            const willOpen = !menu.classList.contains("is-open");
            closeFloatingActions(willOpen ? menu : null);
            if (!willOpen) return;

            activeFloatingActions = menu;
            menu.classList.add("is-open");
            trigger.setAttribute("aria-expanded", "true");
            positionFloatingActions(menu);
        });

        panel?.addEventListener("click", (event) => event.stopPropagation());
        panel?.querySelectorAll("a, button").forEach((item) => {
            item.addEventListener("click", () => closeFloatingActions());
        });
    });

    document.addEventListener("click", () => closeFloatingActions());
    document.addEventListener("keydown", (event) => {
        if (event.key !== "Escape" || !activeFloatingActions) return;
        const trigger = $("[data-floating-actions-trigger]", activeFloatingActions);
        closeFloatingActions();
        trigger?.focus();
    });
    window.addEventListener("resize", () => closeFloatingActions());
    window.addEventListener("scroll", () => closeFloatingActions(), true);

    $$("[data-open-modal]").forEach((button) => {
        button.addEventListener("click", () => {
            const modal = document.getElementById(button.dataset.openModal);
            if (modal) modal.classList.add("active");
        });
    });

    $$("[data-close-modal]").forEach((button) => {
        button.addEventListener("click", () => button.closest(".modal-backdrop")?.classList.remove("active"));
    });

    $$(".modal-backdrop").forEach((backdrop) => {
        backdrop.addEventListener("click", (event) => {
            if (event.target === backdrop) backdrop.classList.remove("active");
        });
    });

    function openModalFromHash() {
        const id = window.location.hash ? window.location.hash.slice(1) : "";
        if (!id) return;
        const modal = document.getElementById(id);
        if (modal && modal.classList.contains("modal-backdrop")) {
            modal.classList.add("active");
        }
    }

    openModalFromHash();
    window.addEventListener("hashchange", openModalFromHash);

    $$("[data-confirm]").forEach((form) => {
        form.addEventListener("submit", (event) => {
            const message = form.dataset.confirm || "هل أنت متأكد من تنفيذ هذا الإجراء؟";
            if (!window.confirm(message)) {
                event.preventDefault();
            }
        });
    });

    $$("[data-toggle-panel]").forEach((button) => {
        button.addEventListener("click", () => {
            const panel = document.getElementById(button.dataset.togglePanel);
            if (panel) panel.classList.toggle("active");
        });
    });

    const moneyInputSelector = [
        "input[data-money-input]",
        'input[name$="_amount"]',
        'input[name="annual_fee"]',
        'input[name="total_amount"]',
        'input[name="amount"]',
        'input[name="deposit_amount"]',
        'input[name="first_payment_amount"]',
        'input[name="original_fee"]',
        'input[name="discount_amount"]',
        'input[name="acceptance_amount"]',
        'input[name="amount_from"]',
        'input[name="amount_to"]',
        'input[name^="allocations"]',
        'input[name^="monthly_salary"]',
        'input[name^="receive_amount"]',
        'input[name="debit[]"]',
        'input[name="credit[]"]'
    ].join(",");

    function toEnglishDigits(value) {
        const map = { "٠": "0", "١": "1", "٢": "2", "٣": "3", "٤": "4", "٥": "5", "٦": "6", "٧": "7", "٨": "8", "٩": "9" };
        return String(value || "").replace(/[٠-٩]/g, (digit) => map[digit] || digit);
    }

    function hasNegativeMarker(value) {
        return /[-−–—﹣－]/.test(toEnglishDigits(value));
    }

    function parseMoney(value) {
        const cleaned = toEnglishDigits(value).replace(/[^\d.]/g, "");
        const amount = Number(cleaned || 0);
        return hasNegativeMarker(value) && amount > 0 ? -amount : amount;
    }

    function formatMoney(value) {
        const raw = String(value ?? "").trim();
        if (raw === "") return "";
        if (hasNegativeMarker(raw) && toEnglishDigits(raw).replace(/[^\d.]/g, "") === "") return "-";
        const amount = parseMoney(value);
        const formatted = Math.abs(amount).toLocaleString("en-US");
        return amount < 0 ? `-${formatted}` : formatted;
    }

    function setupMoneyInput(input) {
        if (!input || input.type === "hidden" || input.dataset.moneyReady === "1") return;
        input.dataset.moneyReady = "1";
        input.type = "text";
        input.inputMode = "numeric";
        input.autocomplete = input.autocomplete || "off";
        input.value = formatMoney(input.value);
    }

    function setupMoneyInputs(root = document) {
        $$(moneyInputSelector, root).forEach(setupMoneyInput);
    }

    window.zuhurParseMoney = parseMoney;
    window.zuhurFormatMoneyInputs = setupMoneyInputs;

    setupMoneyInputs();

    document.addEventListener("focusin", (event) => {
        if (event.target.matches?.(moneyInputSelector)) setupMoneyInput(event.target);
    });

    document.addEventListener("input", (event) => {
        const input = event.target;
        if (!input.matches?.(moneyInputSelector)) return;
        const startFromEnd = input.value.length - input.selectionStart;
        input.value = formatMoney(input.value);
        const nextPosition = Math.max(0, input.value.length - startFromEnd);
        input.setSelectionRange?.(nextPosition, nextPosition);
    });

    document.addEventListener("submit", (event) => {
        if (event.defaultPrevented) return;
        let hasNegativeAmount = false;
        $$(moneyInputSelector, event.target).forEach((input) => {
            const amount = parseMoney(input.value);
            if (amount < 0) {
                hasNegativeAmount = true;
                input.classList.add("field-error");
                return;
            }
            input.classList.remove("field-error");
            input.value = String(amount);
        });
        if (hasNegativeAmount) {
            event.preventDefault();
            window.alert("لا يمكن إدخال أو صرف مبلغ بالسالب.");
        }
    });

    function setupDataTable(table) {
        const rows = Array.from(table.tBodies[0]?.rows || []);
        const pageSize = parseInt(table.dataset.pageSize || "12", 10);
        const searchInput = document.querySelector(`[data-table-search="${table.id}"]`);
        const pagination = document.querySelector(`[data-table-pagination="${table.id}"]`);
        let currentPage = 1;
        let filteredRows = rows.slice();

        function render() {
            const pages = Math.max(1, Math.ceil(filteredRows.length / pageSize));
            currentPage = Math.min(currentPage, pages);
            const start = (currentPage - 1) * pageSize;
            const visible = new Set(filteredRows.slice(start, start + pageSize));

            rows.forEach((row) => {
                row.style.display = visible.has(row) ? "" : "none";
            });

            if (!pagination) return;
            pagination.innerHTML = "";
            if (pages <= 1) return;

            for (let page = 1; page <= pages; page += 1) {
                const button = document.createElement("button");
                button.type = "button";
                button.textContent = String(page);
                button.className = page === currentPage ? "active" : "";
                button.addEventListener("click", () => {
                    currentPage = page;
                    render();
                });
                pagination.appendChild(button);
            }
        }

        if (searchInput) {
            searchInput.addEventListener("input", () => {
                const term = searchInput.value.trim().toLowerCase();
                filteredRows = rows.filter((row) => row.textContent.toLowerCase().includes(term));
                currentPage = 1;
                render();
            });
        }

        $$("th", table).forEach((th, index) => {
            th.classList.add("sortable");
            th.addEventListener("click", () => {
                const direction = th.dataset.direction === "asc" ? "desc" : "asc";
                th.dataset.direction = direction;
                filteredRows.sort((a, b) => {
                    const av = (a.cells[index]?.textContent || "").trim();
                    const bv = (b.cells[index]?.textContent || "").trim();
                    return direction === "asc"
                        ? av.localeCompare(bv, "ar", { numeric: true })
                        : bv.localeCompare(av, "ar", { numeric: true });
                });
                currentPage = 1;
                render();
            });
        });

        render();
    }

    $$("table[data-table]").forEach(setupDataTable);

    function parseCanvasData(canvas) {
        let labels = [];
        let values = [];
        try {
            labels = JSON.parse(canvas.dataset.labels || "[]");
            values = JSON.parse(canvas.dataset.values || "[]");
        } catch (error) {
            labels = [];
            values = [];
        }
        return { labels, values };
    }

    function drawBarChart(canvas) {
        const { labels, values } = parseCanvasData(canvas);
        const context = canvas.getContext("2d");
        const dpr = window.devicePixelRatio || 1;
        const rect = canvas.getBoundingClientRect();
        canvas.width = Math.max(320, rect.width) * dpr;
        canvas.height = (parseInt(canvas.getAttribute("height") || "180", 10)) * dpr;
        context.scale(dpr, dpr);

        const width = canvas.width / dpr;
        const height = canvas.height / dpr;
        context.clearRect(0, 0, width, height);
        context.font = "12px Cairo, Tahoma, sans-serif";
        context.textAlign = "center";

        if (!values.length) {
            context.fillStyle = "#687782";
            context.fillText("لا توجد بيانات كافية للرسم", width / 2, height / 2);
            return;
        }

        const padding = 34;
        const max = Math.max(...values, 1);
        const barGap = 10;
        const barWidth = Math.max(18, (width - padding * 2 - barGap * (values.length - 1)) / values.length);

        context.strokeStyle = "rgba(216, 224, 227, .8)";
        context.lineWidth = 1;
        context.beginPath();
        context.moveTo(padding - 8, height - 35.5);
        context.lineTo(width - padding + 8, height - 35.5);
        context.stroke();

        values.forEach((value, index) => {
            const x = padding + index * (barWidth + barGap);
            const barHeight = ((height - 70) * value) / max;
            const y = height - 36 - barHeight;
            context.fillStyle = index % 2 ? "#FCDB06" : "#118C44";
            if (barHeight > 0) {
                context.beginPath();
                if (typeof context.roundRect === "function") {
                    context.roundRect(x, y, barWidth, barHeight, Math.min(7, barWidth / 3, barHeight / 2));
                    context.fill();
                } else {
                    context.fillRect(x, y, barWidth, barHeight);
                }
            }
            context.fillStyle = "#1f2933";
            context.font = "700 11px Cairo, Tahoma, sans-serif";
            context.fillText(String(value), x + barWidth / 2, Math.max(14, y - 7));
            context.fillStyle = "#687782";
            context.font = "11px Cairo, Tahoma, sans-serif";
            context.fillText(labels[index] || "", x + barWidth / 2, height - 12);
        });
    }

    function drawDoughnutChart(canvas) {
        const { labels, values } = parseCanvasData(canvas);
        const context = canvas.getContext("2d");
        const dpr = window.devicePixelRatio || 1;
        const rect = canvas.getBoundingClientRect();
        canvas.width = Math.max(320, rect.width) * dpr;
        canvas.height = (parseInt(canvas.getAttribute("height") || "180", 10)) * dpr;
        context.scale(dpr, dpr);

        const width = canvas.width / dpr;
        const height = canvas.height / dpr;
        const total = values.reduce((sum, value) => sum + Number(value), 0);
        context.clearRect(0, 0, width, height);
        context.font = "12px Cairo, Tahoma, sans-serif";

        if (!total) {
            context.fillStyle = "#687782";
            context.textAlign = "center";
            context.fillText("لا توجد بيانات كافية للرسم", width / 2, height / 2);
            return;
        }

        const colors = ["#118C44", "#FCDB06", "#c63d3d", "#65727c", "#0D6933", "#118C44"];
        const cx = width * 0.68;
        const cy = height / 2;
        const radius = Math.min(height / 2 - 16, 74);
        let start = -Math.PI / 2;

        values.forEach((value, index) => {
            const slice = (Number(value) / total) * Math.PI * 2;
            context.beginPath();
            context.moveTo(cx, cy);
            context.arc(cx, cy, radius, start, start + slice);
            context.closePath();
            context.fillStyle = colors[index % colors.length];
            context.fill();
            start += slice;
        });

        context.beginPath();
        context.arc(cx, cy, radius * 0.58, 0, Math.PI * 2);
        context.fillStyle = "#fff";
        context.fill();

        labels.forEach((label, index) => {
            const y = 26 + index * 24;
            context.fillStyle = colors[index % colors.length];
            context.fillRect(16, y - 9, 12, 12);
            context.fillStyle = "#1f2933";
            context.textAlign = "right";
            context.fillText(`${label}: ${values[index]}`, width * 0.52, y);
        });
    }

    const monthlyChart = $("#monthlyPaymentsChart");
    if (monthlyChart) drawBarChart(monthlyChart);

    const statusChart = $("#installmentsStatusChart");
    if (statusChart) drawDoughnutChart(statusChart);

    $$('canvas[data-chart="bar"]').forEach(drawBarChart);
    $$('canvas[data-chart="doughnut"]').forEach(drawDoughnutChart);

    const globalSearch = $("#globalStudentSearch");
    const globalResults = $("#globalSearchResults");
    let searchTimer = null;

    if (globalSearch && globalResults) {
        globalSearch.addEventListener("input", () => {
            clearTimeout(searchTimer);
            const query = globalSearch.value.trim();
            if (query.length < 2) {
                globalResults.classList.remove("active");
                globalResults.innerHTML = "";
                return;
            }

            globalResults.classList.add("active");
            globalResults.innerHTML = '<div class="search-result-item">جار البحث...</div>';

            searchTimer = setTimeout(() => {
                fetch(`${buildRootUrl()}ajax/search_students.php?q=${encodeURIComponent(query)}`)
                    .then((response) => response.json())
                    .then((data) => {
                        const items = data.items || [];
                        if (!items.length) {
                            globalResults.innerHTML = '<div class="search-result-item">لا توجد نتائج مطابقة.</div>';
                            return;
                        }

                        globalResults.innerHTML = items.map((item) => `
                            <a class="search-result-item" href="${buildRootUrl()}modules/students/show.php?id=${item.id}">
                                <span><strong>${escapeHtml(item.full_name)}</strong><span class="muted">${escapeHtml(item.student_code)} - ${escapeHtml(item.school_name || "")}</span></span>
                                <span>${escapeHtml(item.guardian_phone || "")}</span>
                            </a>
                        `).join("");
                    })
                    .catch(() => {
                        globalResults.innerHTML = '<div class="search-result-item">تعذر تنفيذ البحث الآن.</div>';
                    });
            }, 280);
        });

        document.addEventListener("click", (event) => {
            if (!globalResults.contains(event.target) && event.target !== globalSearch) {
                globalResults.classList.remove("active");
            }
        });
    }

    function initStudentSearchSelects() {
        $$('select[data-student-search], select[data-account-search]').forEach((select) => {
            if (select.dataset.studentSearchReady === '1') return;
            select.dataset.studentSearchReady = '1';

            const isAccountSearch = select.hasAttribute('data-account-search');

            const options = $$('option', select).map((option) => ({
                value: option.value,
                label: option.textContent.trim(),
                placeholder: option.value === '',
            }));
            const placeholder = options.find((option) => option.placeholder)?.label
                || (isAccountSearch ? 'اكتب اسم الحساب أو الرقم' : 'ابحث باسم الطالب أو رقمه التعريفي');
            const wasRequired = select.required;
            const wrapper = document.createElement('div');
            wrapper.className = 'student-select-search';
            const input = document.createElement('input');
            input.type = 'search';
            input.className = 'student-select-search-input';
            input.placeholder = placeholder;
            input.autocomplete = 'off';
            input.setAttribute('aria-label', placeholder);
            if (wasRequired) input.required = true;
            const results = document.createElement('div');
            results.className = 'student-select-search-results';
            results.setAttribute('role', 'listbox');

            select.required = false;
            select.classList.add('student-select-native');
            select.parentNode.insertBefore(wrapper, select);
            wrapper.append(select, input, results);

            const normalize = (value) => String(value || '')
                .toLowerCase()
                .replace(/[أإآ]/g, 'ا')
                .replace(/ى/g, 'ي')
                .replace(/ة/g, 'ه')
                .replace(/\s+/g, ' ')
                .trim();
            const selectedOption = () => options.find((option) => option.value === select.value);
            const updateValidity = () => {
                input.setCustomValidity(wasRequired && !select.value
                    ? (isAccountSearch ? 'اختر حساباً من القائمة.' : 'اختر طالباً من القائمة.')
                    : '');
            };
            const close = () => results.classList.remove('active');
            const choose = (option) => {
                select.value = option.value;
                input.value = option.value ? option.label : '';
                updateValidity();
                select.dispatchEvent(new Event('change', { bubbles: true }));
                close();
            };
            const render = (query = '') => {
                const term = normalize(query);
                const visible = options
                    .filter((option) => !option.placeholder && (!term || normalize(option.label).includes(term)))
                    .slice(0, 50);
                results.innerHTML = visible.length
                    ? visible.map((option) => `<button type="button" class="student-select-search-option" data-value="${escapeHtml(option.value)}">${escapeHtml(option.label)}</button>`).join('')
                    : `<span class="student-select-search-empty">${isAccountSearch ? 'لا توجد حسابات مطابقة.' : 'لا توجد أسماء مطابقة.'}</span>`;
                results.classList.add('active');
            };

            const initial = selectedOption();
            input.value = initial && !initial.placeholder ? initial.label : '';
            updateValidity();
            input.addEventListener('focus', () => render(input.value));
            input.addEventListener('input', () => {
                if (normalize(input.value) !== normalize(selectedOption()?.label || '')) {
                    select.value = '';
                    select.dispatchEvent(new Event('change', { bubbles: true }));
                }
                updateValidity();
                render(input.value);
            });
            input.addEventListener('keydown', (event) => {
                if (event.key === 'Escape') close();
                if (event.key === 'Enter') {
                    const first = results.querySelector('[data-value]');
                    if (first) {
                        event.preventDefault();
                        choose(options.find((option) => option.value === first.dataset.value));
                    }
                }
            });
            results.addEventListener('mousedown', (event) => {
                const option = event.target.closest('[data-value]');
                if (!option) return;
                event.preventDefault();
                choose(options.find((item) => item.value === option.dataset.value));
            });
            document.addEventListener('click', (event) => {
                if (!wrapper.contains(event.target)) close();
            });
        });
    }

    initStudentSearchSelects();
    window.zuhurInitStudentSearchSelects = initStudentSearchSelects;

    function buildRootUrl() {
        const marker = "/modules/";
        const path = window.location.pathname;
        if (path.includes(marker)) {
            return `${window.location.origin}${path.slice(0, path.indexOf(marker) + 1)}`;
        }
        return `${window.location.origin}${path.replace(/[^/]*$/, "")}`;
    }

    let sessionIdleSeconds = Number(document.body?.dataset.sessionIdleSeconds || 0);
    let lastLocalActivityAt = Date.now();
    let lastHeartbeatAt = Date.now();
    let heartbeatPending = false;
    let idleRedirectStarted = false;
    const heartbeatMinimumGap = 45000;

    function handleSessionRedirect(response) {
        if (!response.redirected) return false;
        const path = new URL(response.url, window.location.href).pathname;
        if (path.endsWith('/login.php') || path.endsWith('/maintenance.php')) {
            idleRedirectStarted = true;
            window.location.assign(response.url);
            return true;
        }
        return false;
    }

    function sendPresenceHeartbeat(force = false) {
        if (document.hidden || heartbeatPending || idleRedirectStarted || sessionIdleSeconds <= 0) return;
        const now = Date.now();
        if (!force && now - lastHeartbeatAt < heartbeatMinimumGap) return;

        heartbeatPending = true;
        fetch(`${buildRootUrl()}ajax/heartbeat.php`, {
            method: "POST",
            credentials: "same-origin",
            cache: "no-store",
            headers: { "X-Requested-With": "XMLHttpRequest" },
        }).then((response) => {
            if (handleSessionRedirect(response)) return null;
            return response.ok ? response.json() : null;
        }).then((payload) => {
            if (payload?.idle_timeout_seconds) {
                sessionIdleSeconds = Number(payload.idle_timeout_seconds);
            }
            lastHeartbeatAt = Date.now();
        }).catch(() => {
            // A failed presence update must not interrupt the employee's work.
        }).finally(() => {
            heartbeatPending = false;
        });
    }

    function registerSessionActivity() {
        if (document.hidden || sessionIdleSeconds <= 0) return;
        lastLocalActivityAt = Date.now();
        sendPresenceHeartbeat(false);
    }

    ["pointerdown", "pointermove", "keydown", "wheel", "touchstart"].forEach((eventName) => {
        document.addEventListener(eventName, registerSessionActivity, { passive: true });
    });

    window.setInterval(() => {
        if (document.hidden || idleRedirectStarted || sessionIdleSeconds <= 0) return;
        const idleMilliseconds = Date.now() - lastLocalActivityAt;
        if (idleMilliseconds >= sessionIdleSeconds * 1000) {
            // This request lets the server perform the authoritative idle check,
            // clear the session, record the event, and redirect to login.
            sendPresenceHeartbeat(true);
            return;
        }
        if (idleMilliseconds < 60000) {
            sendPresenceHeartbeat(false);
        }
    }, 15000);

    document.addEventListener("visibilitychange", () => {
        if (document.hidden || idleRedirectStarted || sessionIdleSeconds <= 0) return;
        if (Date.now() - lastLocalActivityAt >= sessionIdleSeconds * 1000) {
            sendPresenceHeartbeat(true);
            return;
        }
        registerSessionActivity();
    });

    function escapeHtml(value) {
        const div = document.createElement("div");
        div.textContent = value == null ? "" : String(value);
        return div.innerHTML;
    }
})();
