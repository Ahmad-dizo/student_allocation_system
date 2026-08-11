// JavaScript ya kusoma matokeo, kuonyesha madirisha na kutuma allocation.

let students = [];
let uploadedFileName = 'Uploaded File';

const savedFileSearch = document.getElementById('saved-file-search');
// Chuja saved files wakati mtumiaji anaandika jina kwenye sehemu ya utafutaji.
if (savedFileSearch) {
    savedFileSearch.addEventListener('input', () => {
        const query = savedFileSearch.value.trim().toLocaleLowerCase();
        const items = [...document.querySelectorAll('.saved-file-item')];
        let visibleCount = 0;

        items.forEach(item => {
            const matches = !query || (item.dataset.search || '').includes(query);
            item.classList.toggle('hidden', !matches);
            if (matches) visibleCount++;
        });

        const noResults = document.getElementById('saved-file-no-results');
        if (noResults) noResults.classList.toggle('hidden', visibleCount !== 0);
    });
}

// Dirisha la kuonyesha processing pamoja na uwezo wa kusitisha request.
let abortController = null;

function showLoading(message = 'Processing allocation, please wait...') {
    abortController = new AbortController();
    
    let modal = document.getElementById('loading-modal');
    if (!modal) {
        modal = document.createElement('div');
        modal.id = 'loading-modal';
        document.body.appendChild(modal);
    }

    modal.innerHTML = `
        <div class="fixed inset-0 bg-black/50 flex items-center justify-center z-50">
            <div class="bg-white rounded-lg shadow-2xl max-w-sm mx-4 p-8 text-center space-y-4">
                <div class="flex justify-center">
                    <div class="animate-spin h-12 w-12 border-4 border-blue-200 border-t-blue-600 rounded-full"></div>
                </div>
                <p class="text-sm font-medium text-slate-700">${message}</p>
                <p class="text-xs text-slate-500">This may take a few moments...</p>
                <button id="cancel-btn" class="w-full bg-slate-300 hover:bg-slate-400 text-slate-900 font-bold py-2.5 rounded text-sm">Cancel</button>
            </div>
        </div>
    `;

    const cancelBtn = modal.querySelector('#cancel-btn');
    cancelBtn.addEventListener('click', () => {
        showConfirm('Are you sure you want to cancel the allocation process?', () => {
            if (abortController) abortController.abort();
            hideLoading();
            showModal('Allocation cancelled.', 'info');
        }, 'Cancel Allocation');
    });
}

function hideLoading() {
    // Ondoa dirisha la loading baada ya request kukamilika au kusitishwa.
    const modal = document.getElementById('loading-modal');
    if (modal) modal.remove();
}

// Dirisha la ujumbe wa success, error, taarifa au tahadhari.
function showModal(message, type = 'info', onClose = null) {
    let modal = document.getElementById('custom-modal');
    if (!modal) {
        modal = document.createElement('div');
        modal.id = 'custom-modal';
        document.body.appendChild(modal);
    }

    const colors = {
        success: 'bg-emerald-50 border-emerald-200 text-emerald-900',
        error: 'bg-red-50 border-red-200 text-red-900',
        info: 'bg-blue-50 border-blue-200 text-blue-900',
        warning: 'bg-amber-50 border-amber-200 text-amber-900'
    };

    const icons = {
        success: '✓',
        error: '✕',
        info: 'ℹ',
        warning: '⚠'
    };

    const buttonColors = {
        success: 'bg-emerald-600 hover:bg-emerald-700',
        error: 'bg-red-600 hover:bg-red-700',
        info: 'bg-blue-600 hover:bg-blue-700',
        warning: 'bg-amber-600 hover:bg-amber-700'
    };

    modal.innerHTML = `
        <div class="fixed inset-0 bg-black/50 flex items-center justify-center z-50">
            <div class="bg-white rounded-lg shadow-2xl max-w-sm mx-4 border ${colors[type]} border-2">
                <div class="p-6 space-y-4">
                    <div class="flex items-start gap-3">
                        <div class="text-2xl font-bold">${icons[type]}</div>
                        <p class="text-sm leading-relaxed font-medium">${message}</p>
                    </div>
                    <button onclick="document.getElementById('custom-modal').remove()" class="w-full ${buttonColors[type]} text-white font-bold py-2.5 rounded text-sm">OK</button>
                </div>
            </div>
        </div>
    `;

    const button = modal.querySelector('button');
    button.addEventListener('click', () => {
        modal.remove();
        if (onClose) onClose();
    });
}

// Dirisha la kuthibitisha kitendo muhimu kama logout au kufuta file.
function showConfirm(message, onConfirm, confirmLabel = 'Confirm') {
    let modal = document.getElementById('custom-confirm');
    if (!modal) {
        modal = document.createElement('div');
        modal.id = 'custom-confirm';
        document.body.appendChild(modal);
    }

    modal.innerHTML = `
        <div class="fixed inset-0 bg-black/50 flex items-center justify-center z-50">
            <div class="bg-white rounded-lg shadow-2xl w-full max-w-sm mx-4 border border-slate-200 overflow-hidden">
                <div class="bg-slate-900 text-white px-5 py-4">
                    <p class="text-xs uppercase text-slate-400 font-bold">Stream Allocation System</p>
                    <h2 class="text-base font-bold mt-1">Confirm Action</h2>
                </div>
                <div class="p-5 space-y-5">
                    <div class="flex items-start gap-3">
                        <div class="text-2xl font-bold text-amber-900">⚠</div>
                        <p class="text-sm leading-relaxed text-slate-700">${message}</p>
                    </div>
                    <div class="flex gap-3">
                        <button onclick="document.getElementById('custom-confirm').remove()" class="flex-1 bg-slate-200 hover:bg-slate-300 text-slate-900 font-bold py-2.5 rounded text-sm">Cancel</button>
                        <button id="confirm-btn" class="flex-1 bg-red-600 hover:bg-red-700 text-white font-bold py-2.5 rounded text-sm">${confirmLabel}</button>
                    </div>
                </div>
            </div>
        </div>
    `;

    const confirmBtn = modal.querySelector('#confirm-btn');
    confirmBtn.addEventListener('click', () => {
        modal.remove();
        if (onConfirm) onConfirm();
    });
}

const subjectMap = {
    // Patterns zinazotambua kila somo na grade yake kwenye matokeo ya NECTA.
    math: /B\/MATH-'?([ABCDF])'?|MATH-'?([ABCDF])'?/i,
    physics: /PHY-'?([ABCDF])'?/i,
    chemistry: /CHEM-'?([ABCDF])'?/i,
    biology: /BIO-'?([ABCDF])'?/i,
    english: /ENGL-'?([ABCDF])'?|ENG-'?([ABCDF])'?/i,
    kiswahili: /KISW-'?([ABCDF])'?/i,
    history: /HIST-'?([ABCDF])'?/i,
    geography: /GEO-'?([ABCDF])'?/i,
    bookkeeping: /B\/KEEPING-'?([ABCDF])'?|BOOKKEEPING-'?([ABCDF])'?/i,
    commerce: /COMM-'?([ABCDF])'?/i
};

function grade(text, key) {
    const m = text.match(subjectMap[key]);
    // Somo lisilopo maana yake hakulifanya; liache tupu, isipokuwa F imeandikwa wazi.
    if (!m) return '';
    return (m[1] || m[2] || 'F').toUpperCase();
}

function cleanCell(value) {
    // Safisha spaces na alama za nukuu kwenye cell ya spreadsheet.
    return String(value || '').trim().replace(/^["']|["']$/g, '').trim();
}

function normalizeExamNumber(value) {
    // Sawazisha candidate number na kuondoa spaces zisizo na maana.
    const compact = cleanCell(value).toUpperCase().replace(/\s+/g, '');
    const match = compact.match(/[SP]\d{4}\/\d{4}/);
    return match ? match[0] : '';
}

function normalizeSex(value) {
    // Geuza aina tofauti za kuandika jinsia kuwa M au F.
    const sex = cleanCell(value).toUpperCase();
    if (['M', 'MALE', 'ME', 'BOY'].includes(sex)) return 'M';
    if (['F', 'FEMALE', 'KE', 'GIRL'].includes(sex)) return 'F';
    return '';
}

function normalizeDivision(value) {
    // Geuza Division za namba/maneno kuwa muundo mmoja unaotumiwa na mfumo.
    const division = cleanCell(value).toUpperCase().replace(/^DIV(?:ISION)?[\s:.-]*/, '');
    const roman = {
        ONE: 'I', TWO: 'II', THREE: 'III', FOUR: 'IV',
        '1': 'I', '2': 'II', '3': 'III', '4': 'IV',
        REFERRED: '0', FAILED: '0', FAIL: '0'
    };
    const normalized = roman[division] || division;
    return ['I', 'II', 'III', 'IV', '0', 'ABS'].includes(normalized) ? normalized : '';
}

function parseWorkbook(workbook) {
    // Soma sheets zote za Excel na ziunganishe kabla ya kuchambua wanafunzi.
    const sheets = workbook.SheetNames.map(name => XLSX.utils.sheet_to_csv(workbook.Sheets[name], { blankrows: false }));
    const combined = sheets.filter(Boolean).join('\n');
    if (!combined.trim()) throw new Error('The workbook does not contain readable rows.');
    parseText(combined);
}

function metadataFromSourceRow(text, match) {
    // Pata Sex, Points na Division kutoka row ileile yenye exam number.
    const lineStart = text.lastIndexOf('\n', match.index) + 1;
    const nextLine = text.indexOf('\n', match.index);
    const lineEnd = nextLine === -1 ? text.length : nextLine;
    const sourceRow = text.slice(lineStart, lineEnd).replace(/\r/g, '');

    // Excel hutumia koma; pasted text inaweza kutumia tab, semicolon au spaces.
    let cells;
    if (/[,;\t]/.test(sourceRow)) {
        cells = sourceRow.split(/[,;\t]/).map(cleanCell);
    } else {
        cells = sourceRow.trim().split(/\s+/).map(cleanCell);
    }

    const examNumber = match[0].toUpperCase();
    let examIndex = cells.findIndex(cell => cell.toUpperCase() === examNumber);
    if (examIndex < 0) examIndex = 0;
    const values = cells.slice(examIndex + 1);

    const sex = values.map(normalizeSex).find(Boolean) || '';

    // Pendelea Division iliyo baada ya points ili kuepuka namba za columns nyingine.
    let division = '';
    let pointsValue = '';
    const divisionFromCell = value => {
        return normalizeDivision(value);
    };

    for (let i = 0; i < values.length; i++) {
        const value = divisionFromCell(values[i]);
        if (value) {
            const previous = cleanCell(values[i - 1] || '');
            if (/^\d+$/.test(previous) || previous === '-' || value === 'ABS') {
                division = value;
                pointsValue = previous;
                break;
            }
        }
    }

    // Tafuta sehemu nyingine ikiwa spreadsheet haijaweka Division karibu na Points.
    if (!division) {
        for (const value of values) {
            division = divisionFromCell(value);
            if (division) break;
        }
    }

    // Tafuta points peke yake ikiwa columns hazijapangiliwa karibu.
    if (!pointsValue) {
        pointsValue = values.find(value => {
            const numeric = parseInt(value, 10);
            return /^\d{1,2}$/.test(value) && numeric >= 7 && numeric <= 35;
        }) || '';
    }

    // Ikiwa points zipo lakini Division haipo, ikokotoe kwa viwango vya NECTA.
    if (!division && /^\d+$/.test(pointsValue)) {
        const points = parseInt(pointsValue, 10);
        if (points <= 17) division = 'I';
        else if (points <= 21) division = 'II';
        else if (points <= 25) division = 'III';
        else if (points <= 33) division = 'IV';
        else division = '0';
    } else if (!division && pointsValue === '-') {
        division = 'ABS';
    }

    return {
        sex,
        division,
        points: /^\d+$/.test(pointsValue) ? parseInt(pointsValue, 10) : ''
    };
}

function parseText(text) {
    // Kubali spaces zinazoongezwa na baadhi ya spreadsheet exports.
    text = String(text || '').replace(/([SP])\s*(\d{4})\s*\/\s*(\d{4})/gi, '$1$2/$3');
    const matches = [...text.matchAll(/[SP]\d{4}\/\d{4}/gi)];
    const map = new Map();
    matches.forEach((m, i) => {
        const start = m.index;
        const end = i + 1 < matches.length ? matches[i + 1].index : text.length;
        const block = text.slice(start, end).replace(/\s+/g, ' ');
        // Tambua separators tofauti na uhifadhi Sex pamoja na Division ya chanzo.
        const separator = '(?:\\s*[,;|]\\s*|\\s+)';
        const head = block.match(new RegExp(
            '^([SP]\\d{4}\\/\\d{4})' + separator +
            '\"?([MF])\"?' + separator +
            '\"?(\\d+|-)\"?' + separator +
            '\"?(ABS|IV|III|II|I|0)\"?',
            'i'
        ));

        // Njia mbadala kwa matokeo ya NECTA yasiyo kwenye table kamili.
        const sexMatch = block.match(/^[SP]\d{4}\/\d{4}[\s,;|]+\"?([MF])\"?/i);
        const divisionMatch = block.match(
            /^[SP]\d{4}\/\d{4}[\s,;|]+\"?[MF]\"?[\s,;|]+\"?(?:\d+|-)\"?[\s,;|]+\"?(ABS|IV|III|II|I|0)\"?/i
        );
        const rowMetadata = metadataFromSourceRow(text, m);
        
        const name = m[0].toUpperCase();
        map.set(name, {
            name,
            schoolName: uploadedFileName,
            parsedSex: head
                ? head[2].toUpperCase()
                : (rowMetadata.sex || (sexMatch ? sexMatch[1].toUpperCase() : '')),
            parsedPoints: head && head[3] !== '-'
                ? parseInt(head[3], 10)
                : rowMetadata.points,
            parsedDivision: head
                ? head[4].toUpperCase()
                : (rowMetadata.division || (divisionMatch ? divisionMatch[1].toUpperCase() : '')),
            math: grade(block, 'math'),
            physics: grade(block, 'physics'),
            chemistry: grade(block, 'chemistry'),
            biology: grade(block, 'biology'),
            english: grade(block, 'english'),
            kiswahili: grade(block, 'kiswahili'),
            history: grade(block, 'history'),
            geography: grade(block, 'geography'),
            bookkeeping: grade(block, 'bookkeeping'),
            commerce: grade(block, 'commerce')
        });
    });
    students = [...map.values()];
    render();
}

function render() {
    // Chora upya preview table kwa wanafunzi wote waliotambuliwa.
    document.getElementById('student-count').textContent = students.length;
    const body = document.getElementById('preview-body');
    body.innerHTML = students.map(s => `
        <tr class="border-t border-slate-100">
            <td class="p-3 font-mono font-bold">${s.name}</td>
            <td class="p-3">${s.parsedSex || ''}</td>
            <td class="p-3">${s.parsedPoints || ''}</td>
            <td class="p-3">${s.parsedDivision || ''}</td>
            <td class="p-3 font-mono">${s.history}</td>
            <td class="p-3 font-mono">${s.geography}</td>
            <td class="p-3 font-mono">${s.kiswahili}</td>
            <td class="p-3 font-mono">${s.english}</td>
            <td class="p-3 font-mono">${s.physics}</td>
            <td class="p-3 font-mono">${s.chemistry}</td>
            <td class="p-3 font-mono">${s.biology}</td>
            <td class="p-3 font-mono">${s.math}</td>
            <td class="p-3 font-mono">${s.commerce}</td>
            <td class="p-3 font-mono">${s.bookkeeping}</td>
            <td class="p-3 text-right">${s.allocatedStream || '-'}</td>
        </tr>
    `).join('');
}

const parseButton = document.getElementById('parse-btn');
if (parseButton) {
parseButton.addEventListener('click', () => parseText(document.getElementById('paste-area').value));

document.getElementById('file-input').addEventListener('change', event => {
    // Soma Excel kama binary; CSV/TXT kama maandishi ya kawaida.
    const file = event.target.files[0];
    if (!file) return;
    uploadedFileName = file.name.replace(/\.[^.]+$/, '');
    const reader = new FileReader();
    reader.onload = e => {
        try {
            if (file.name.toLowerCase().match(/\.xlsx?$/)) {
                if (typeof XLSX === 'undefined') throw new Error('The Excel reader did not load. Check the internet connection and refresh the page.');
                const wb = XLSX.read(new Uint8Array(e.target.result), { type: 'array', cellDates: false });
                const rows = wb.SheetNames.map(name => XLSX.utils.sheet_to_csv(wb.Sheets[name], { blankrows: false })).filter(Boolean).join('\n');
                document.getElementById('paste-area').value = rows;
                parseWorkbook(wb);
            } else {
                const content = String(e.target.result || '');
                document.getElementById('paste-area').value = content;
                parseText(content);
            }
            if (students.length === 0) {
                showModal('No valid exam numbers were found. Expected an exam number such as S1234/0001. Check whether the file is password-protected or uses a different format.', 'warning');
            }
        } catch (error) {
            students = [];
            render();
            showModal('This file could not be read: ' + error.message, 'error');
        }
    };
    reader.onerror = () => showModal('The selected file could not be opened by the browser.', 'error');
    if (file.name.toLowerCase().match(/\.xlsx?$/)) reader.readAsArrayBuffer(file);
    else reader.readAsText(file);
});

document.getElementById('allocate-btn').addEventListener('click', async () => {
    // Tuma wanafunzi wote allocate.php kwa request moja ya FormData.
    if (students.length === 0) {
        showModal('No students found. Upload a file or paste results first.', 'warning');
        return;
    }

    const btn = document.getElementById('allocate-btn');
    btn.disabled = true;
    btn.style.opacity = '0.6';
    btn.style.cursor = 'not-allowed';

    showLoading(`Processing ${students.length} students, please wait...`);

    const form = new FormData();
    form.append('action', 'bulk');
    form.append('file_name', uploadedFileName);
    form.append('students_json', JSON.stringify(students));

    try {
        const res = await fetch('allocate.php', { 
            method: 'POST', 
            body: form, 
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            signal: abortController.signal
        });

        if (!res.ok) {
            throw new Error('Server returned status ' + res.status);
        }

        const text = await res.text();
        
        // Jaribu kusoma JSON na ushughulikie jibu lisilo JSON kwa usalama.
        let json;
        try {
            json = JSON.parse(text);
        } catch (e) {
            hideLoading();
            btn.disabled = false;
            btn.style.opacity = '1';
            btn.style.cursor = 'pointer';
            showModal('Unexpected server response. Please try again.', 'error');
            console.error('Response:', text);
            return;
        }

        hideLoading();

        if (json.status !== 'success') {
            btn.disabled = false;
            btn.style.opacity = '1';
            btn.style.cursor = 'pointer';
            showModal(json.message || 'Allocation failed.', 'error');
            return;
        }

        json.data.forEach((row, i) => students[i].allocatedStream = row.stream);
        render();
        showModal(json.message, 'success', () => {
            // Baada ya allocation nenda Saved Files; mtumiaji atafungua kwa View.
            window.location.href = 'index.php?saved=1';
        }, 'Cancel Allocation');
    } catch (error) {
        hideLoading();
        btn.disabled = false;
        btn.style.opacity = '1';
        btn.style.cursor = 'pointer';

        if (error.name === 'AbortError') {
            // Mtumiaji amesitisha request na ujumbe tayari umeonyeshwa.
            return;
        }

        showModal('Network error: ' + error.message, 'error');
        console.error('Error:', error);
    }
});
}
