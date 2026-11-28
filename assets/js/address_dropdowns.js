(function () {
    'use strict';

    let datasets = null;

    async function loadDatasets() {
        if (datasets) return datasets;
        const base = window.BloodSyncAddressBase || '../address/';
        const names = ['refregion.json', 'refprovince.json', 'refcitymun.json', 'refbrgy.json'];
        const responses = await Promise.all(names.map(function (name) {
            return fetch(base + name).then(function (response) {
                if (!response.ok) throw new Error('Unable to load ' + name);
                return response.json();
            });
        }));
        datasets = {
            regions: responses[0].RECORDS || [],
            provinces: responses[1].RECORDS || [],
            citymun: responses[2].RECORDS || [],
            barangays: responses[3].RECORDS || []
        };
        return datasets;
    }

    function populate(select, rows, valueKey, textKey, placeholder) {
        select.innerHTML = '<option value="">' + placeholder + '</option>';
        rows.forEach(function (row) {
            const option = document.createElement('option');
            option.value = row[valueKey];
            option.textContent = row[textKey];
            select.appendChild(option);
        });
        select.disabled = rows.length === 0;
    }

    window.initBloodSyncAddressDropdowns = async function (prefix, saved) {
        const region = document.getElementById(prefix + 'Region');
        const province = document.getElementById(prefix + 'Province');
        const citymun = document.getElementById(prefix + 'CityMun');
        const barangay = document.getElementById(prefix + 'Barangay');
        if (!region || !province || !citymun || !barangay) return;

        saved = saved || {};
        const data = await loadDatasets();
        populate(region, data.regions, 'regCode', 'regDesc', 'Select Region');

        province.disabled = true;
        citymun.disabled = true;
        barangay.disabled = true;

        region.addEventListener('change', function () {
            const rows = data.provinces.filter(function (row) { return row.regCode === region.value; });
            populate(province, rows, 'provCode', 'provDesc', 'Select Province');
            populate(citymun, [], 'citymunCode', 'citymunDesc', 'Select Province First');
            populate(barangay, [], 'brgyCode', 'brgyDesc', 'Select City/Municipality First');
        });
        province.addEventListener('change', function () {
            const rows = data.citymun.filter(function (row) {
                return row.provCode === province.value;
            });
            populate(citymun, rows, 'citymunCode', 'citymunDesc', 'Select City/Municipality');
            populate(barangay, [], 'brgyCode', 'brgyDesc', 'Select City/Municipality First');
        });
        citymun.addEventListener('change', function () {
            const rows = data.barangays.filter(function (row) {
                return row.citymunCode === citymun.value && row.provCode === province.value;
            });
            populate(barangay, rows, 'brgyCode', 'brgyDesc', 'Select Barangay');
        });

        if (saved.region_code) {
            region.value = saved.region_code;
            region.dispatchEvent(new Event('change'));
        }
        if (saved.province_code) {
            province.value = saved.province_code;
            province.dispatchEvent(new Event('change'));
        }
        if (saved.citymun_code) {
            citymun.value = saved.citymun_code;
            citymun.dispatchEvent(new Event('change'));
        }
        if (saved.barangay_code) barangay.value = saved.barangay_code;
    };
})();
