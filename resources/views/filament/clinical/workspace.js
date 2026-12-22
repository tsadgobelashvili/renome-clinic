(function (state, config, backup = null, selectDoctor = null, syncPending = null) {
    return {
        rows: state, config, draftBackup: backup, labSearch: '', labPage: 1, draft: {}, editing: null, error: '', dirty: false,
        init() {
            this.rows = Object.values(this.rows || []).map(row => ({...row, _clinical_key: row._clinical_key || this.rowKey()}));
            if (this.draftBackup?.direction) {
                this.draft = JSON.parse(JSON.stringify(this.draftBackup));
                const index = this.rows.findIndex(row => row._clinical_key === this.draft._clinical_key);
                this.editing = index >= 0 ? index : null;
            }
            else this.reset();
            this.syncDraft();
            this.$watch('draft', () => this.syncDraft());
            this.$watch('draft.upper_quantity', () => this.jawQuantitiesChanged());
            this.$watch('draft.lower_quantity', () => this.jawQuantitiesChanged());
        },
        setProcedureDate(value) {
            this.draft.date_entry = value; this.draft.date_explicit = true;
            const text = value.trim();
            this.draft.treatment_date = /^\d{2}\.\d{2}\.\d{4}$/.test(text) ? text.split('.').reverse().join('-') : text;
        },
        rowKey() { return 'clinical-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2); },
        draftState(row, fresh = false) {
            const normalize = value => {
                if (Array.isArray(value)) return value.map(normalize).filter(v => v !== null);
                if (value && typeof value === 'object') return Object.fromEntries(Object.keys(value).sort().filter(k => !k.startsWith('_')).map(k => [k,normalize(value[k])]).filter(([,v]) => v !== null && !(typeof v === 'object' && Object.keys(v).length === 0)));
                return value === undefined || value === null || value === false || String(value).trim() === '' || value === 0 ? null : String(value).trim();
            };
            const value = {...row};
            delete value.date_entry; delete value.date_explicit;
            if (!value.tooth_entry_invalid) delete value.tooth_entry;
            if (fresh) {
                delete value.direction;
                if (!row.date_explicit || row.treatment_date === this.config.treatmentDate) delete value.treatment_date;
            }
            return JSON.stringify(normalize(value));
        },
        syncDraft() {
            this.dirty = this.editing === null
                ? this.draftState(this.draft, true) !== '{}'
                : this.draftState(this.draft) !== this.draftState(this.rows[this.editing]);
            this.draftBackup = this.dirty || this.editing !== null ? JSON.parse(JSON.stringify(this.draft)) : null;
            if (syncPending) syncPending(this.dirty, this.draftBackup);
        },
        reset(direction = 'surgery') { this.editing = null; this.draft = {direction, type: '', treatment_date: this.config.treatmentDate || '', _default_date: this.config.treatmentDate || '', teeth: [], lab_links: [], implant_overrides: [], notes: ''}; this.error = ''; this.syncDraft(); this.$nextTick(() => this.syncDraft()); },
        changeDirection(direction) { if (this.editing === null && direction !== this.draft.direction) delete this.draft.shade; this.draft.direction = direction; this.draft.type = ''; this.error = ''; if(this.config.jawQuantities){for(const key of ['upper_quantity','lower_quantity','quantity','jaw_mode','_clinical_jaw_state','_clinical_had_jaws','_clinical_manual_quantity'])delete this.draft[key];} },
        visibleDirections() { return this.config.directions || {}; },
        availableProcedures() { const all=this.config.procedures?.[this.draft.direction] || {}; if(this.draft.direction !== 'orthopedics')return all; const allowed=['zirconia','temporary_crown','denture','implant_denture']; if(this.editing !== null)allowed.push(this.draft.type); return Object.fromEntries(Object.entries(all).filter(([k])=>allowed.includes(k))); },
        isCrown() { return ['zirconia','temporary_crown'].includes(this.draft.type); },
        isDenture() { return ['denture','implant_denture'].includes(this.draft.type); },
        stage(type) { return ['temporary_fixation','temporary_crown'].includes(type) ? 'temporary' : 'permanent'; },
        procedureChanged() { if (this.editing === null) delete this.draft.shade; this.error = ''; if(this.config.jawQuantities && this.editing === null){for(const key of ['upper_quantity','lower_quantity','quantity','_clinical_jaw_state','_clinical_had_jaws','_clinical_manual_quantity'])delete this.draft[key];this.draft.jaw_mode=this.draft.type==='implantation';} if(this.draft.type!=='implantation')delete this.draft.jaw_mode; if(this.isDenture()){delete this.draft.upper_quantity;delete this.draft.lower_quantity;} this.syncToothQuantity(); this.jawQuantitiesChanged(); },
        needsLocation() { return ['sinus_lift','augmentation'].includes(this.draft.type) || this.isDenture() || this.draft.direction === 'orthopedics' && !this.isCrown() && !(this.isFixation() && this.draft.lab_links.length); },
        usesJawQuantities() { return ['implantation','zirconia','temporary_crown'].includes(this.draft.type); },
        hasJawQuantities() { return [this.draft.upper_quantity,this.draft.lower_quantity].some(v=>v!==undefined && v!==null && v!==''); },
        jawQuantitiesChanged() {
            if(this.isDenture()){this.draft.quantity=this.draft.jaw==='both'?2:this.draft.jaw?1:'';return;}
            if(!this.usesJawQuantities())return;
            const state=JSON.stringify([this.draft.upper_quantity || '',this.draft.lower_quantity || '']);
            if(state===this.draft._clinical_jaw_state)return;
            if(this.hasJawQuantities()){
                if(!this.draft._clinical_had_jaws)this.draft._clinical_manual_quantity=this.draft.quantity;
                this.draft.quantity=Number(this.draft.upper_quantity || 0)+Number(this.draft.lower_quantity || 0);
            }else if(this.draft._clinical_had_jaws)this.draft.quantity=this.draft._clinical_manual_quantity ?? '';
            this.draft._clinical_had_jaws=this.hasJawQuantities();this.draft._clinical_jaw_state=state;
            if(this.isCrown() && this.draft.lab_links.length===1)this.draft.lab_links[0].quantity=this.draft.quantity;
        },
        enterTeeth(value) {
            this.draft.tooth_entry = value;
            const text = value.trim();
            const tokens = text ? text.split(/[\s,;|/]+/).filter(Boolean) : [];
            const teeth = tokens.map(token => token.replace('.', ''));
            const valid = tokens.every((token,index) => /^[1-8]\.?[1-8]$/.test(token) && /^(?:[1-4][1-8]|[5-8][1-5])$/.test(teeth[index]));
            this.draft.tooth_entry_invalid = !valid;
            if (!valid) { this.error = this.config.labels.validation.invalid; return; }
            this.error = ''; this.draft.teeth = [...new Set(teeth)]; this.syncToothQuantity();
        },
        syncToothQuantity() {
            if (['extraction','filling','root_canal','restoration','implant_removal'].includes(this.draft.type)) this.draft.quantity = this.draft.teeth.length;
            this.syncImplantQuantity();
        },
        clearToothEntry() { delete this.draft.tooth_entry; delete this.draft.tooth_entry_invalid; },
        syncImplantQuantity() { if (this.draft.type === 'implantation' && this.draft.teeth.length) { if(this.config.jawQuantities){this.draft.upper_quantity=this.draft.teeth.filter(t=>Number(t)<30).length || '';this.draft.lower_quantity=this.draft.teeth.filter(t=>Number(t)>=30).length || '';this.draft.jaw_mode=true;this.jawQuantitiesChanged();}else this.draft.quantity = this.draft.teeth.length;} },
        toggleTooth(tooth) { this.clearToothEntry(); tooth = String(tooth); this.draft.teeth = this.draft.teeth.includes(tooth) ? this.draft.teeth.filter(t => t !== tooth) : [...this.draft.teeth, tooth]; this.syncToothQuantity(); },
        selectJaw(jaw) { this.clearToothEntry(); const upper = ['18','17','16','15','14','13','12','11','21','22','23','24','25','26','27','28']; const lower = ['48','47','46','45','44','43','42','41','31','32','33','34','35','36','37','38']; this.draft.teeth = jaw === 'upper' ? upper : jaw === 'lower' ? lower : jaw === 'both' ? [...upper,...lower] : []; this.syncToothQuantity(); },
        isFixation() { return ['temporary_fixation','permanent_fixation','zirconia','temporary_crown','denture','implant_denture'].includes(this.draft.type); },
        quantity(row) { return (row.lab_links || []).length ? row.lab_links.reduce((n,l) => n + Number(l.quantity || 0),0) : (row.teeth || []).length && ['extraction','filling','root_canal','restoration'].includes(row.type) ? row.teeth.length : row.quantity || '—'; },
        suggestedType(job) { if(this.isFixation())return this.draft.type; if(this.config.jawQuantities){if(job.material_code==='other')return '';return job.material_code==='pmma' || job.suggested_type==='temporary_fixation' ? 'temporary_crown':'zirconia';} return job.suggested_type || 'permanent_fixation'; },
        remaining(job) { const type = this.suggestedType(job); const stage = this.stage(type) === 'temporary' ? 'temporary_fixed' : 'permanent_fixed'; const staged = this.rows.reduce((sum,row,index) => index === this.editing || this.stage(row.type) !== this.stage(type) ? sum : sum + (row.lab_links || []).filter(l => Number(l.lab_main_work_id) === Number(job.id)).reduce((n,l) => n + Number(l.quantity),0),0); return Math.max(0,job.quantity - job[stage] - staged); },
        selectJob(job) {
            if(!this.suggestedType(job)){this.error=this.config.labels.choose_procedure;return;}
            if (!this.config.jobs.some(j => Number(j.id) === Number(job.id)) || this.draft.lab_links.some(l => Number(l.lab_main_work_id) === Number(job.id)) || this.remaining(job) < 1) return;
            if (!this.config.patient) { this.error = this.config.labels.validation.patient; return; }
            if (this.config.doctor && job.doctor_key && String(this.config.doctor) !== String(job.doctor_key)) return;
            if (!this.config.doctor && !job.doctor_key && selectDoctor) { this.error = this.config.labels.validation.doctor; return; }
            let identity = false;
            if (job.patient_id !== this.config.patient && !job.associated) {
                identity = confirm(this.config.labels.association_confirm + '\n' + this.config.patientName + ' ↔ ' + job.patient_name + '\n' + job.material + ' · ' + this.remaining(job));
                if (!identity) return;
            }
            if (this.editing === null || !Object.prototype.hasOwnProperty.call(this.draft, 'shade')) this.draft.shade = job.shade ?? '';
            const quantity = this.remaining(job); this.draft.type = this.suggestedType(job); this.draft.direction = 'orthopedics';
            this.draft.material = job.material; this.draft.quantity = quantity + (this.config.jawQuantities ? this.draft.lab_links.reduce((n,l)=>n+Number(l.quantity||0),0) : 0); this.draft.jaw = job.jaw || ''; this.error = '';
            this.draft.lab_links.push({lab_main_work_id: job.id, patient_name: job.patient_name, doctor_name: job.doctor_name, material: job.material, jaw: job.jaw || '', quantity, notes: '', identity_confirmed: identity, confirmed: false});
            if (!this.config.doctor && job.doctor_key) {
                this.config.doctor = job.doctor_key;
                if (selectDoctor) this.$nextTick(() => selectDoctor(job.doctor_key, job.id, this.draft));
            }
        },
        sourceChanged() { const source = this.config.sources.find(s => Number(s.id) === Number(this.draft.source_visit_item_id)); if (source) { this.clearToothEntry(); this.draft.teeth = [...source.teeth].map(String); this.syncToothQuantity(); } },
        addOverride(tooth) { if (!this.draft.implant_overrides.some(o => o.tooth === tooth)) this.draft.implant_overrides.push({tooth, diameter: this.draft.diameter || '', length: this.draft.length || ''}); },
        commit() {
            this.error = '';
            if(this.draft.tooth_entry_invalid) { this.error = this.config.labels.validation.invalid; return; }
            if(this.config.jawQuantities && ['implantation','zirconia','temporary_crown','denture','implant_denture'].includes(this.draft.type)) {
                this.jawQuantitiesChanged(); const u=Number(this.draft.upper_quantity || 0),l=Number(this.draft.lower_quantity || 0),q=Number(this.draft.quantity || 0);
                const top=this.draft.teeth.filter(t=>Number(t)<30).length, bottom=this.draft.teeth.length-top;
                if((this.draft.upper_quantity!==undefined && this.draft.upper_quantity!==null && this.draft.upper_quantity!=='' && (!Number.isInteger(u)||u<1)) || (this.draft.lower_quantity!==undefined && this.draft.lower_quantity!==null && this.draft.lower_quantity!=='' && (!Number.isInteger(l)||l<1)) || (!Number.isInteger(q)||q<1) || u+l>q || !this.isDenture() && Math.max(u,top)+Math.max(l,bottom)>q || (u||l) && (top>u && (this.draft.type==='implantation'||u) || bottom>l && (this.draft.type==='implantation'||l)) || this.isDenture() && !['upper','lower','both'].includes(this.draft.jaw)) {this.error=this.config.labels.jaw_quantity_invalid;return;}
            }
            if (['implantation','implant_removal'].includes(this.draft.type)) {
                if ((this.draft.quantity === undefined || this.draft.quantity === '') && this.draft.teeth.length) this.draft.quantity = this.draft.teeth.length;
                if (!Number.isInteger(Number(this.draft.quantity)) || Number(this.draft.quantity) < 1 || Number(this.draft.quantity) > 100) { this.error = this.config.labels.validation.invalid; return; }
            }
            if (!this.draft.type) { this.error = this.config.labels.choose_procedure; return; }
            if (['extraction','filling','root_canal','restoration'].includes(this.draft.type) && !this.draft.teeth.length) { this.error = this.config.labels.select_teeth; return; }
            if (this.editing === null && !this.draft.date_explicit && this.draft.treatment_date === this.draft._default_date) this.draft.treatment_date = this.config.treatmentDate;
            if (!this.draft.treatment_date && !this.draft.date_explicit) this.draft.treatment_date = this.config.treatmentDate;
            const selectedDate = this.draft.treatment_date || '';
            const parsedDate = new Date(selectedDate + 'T00:00:00Z');
            if (!/^\d{4}-\d{2}-\d{2}$/.test(selectedDate) || !Number.isFinite(parsedDate.getTime()) || parsedDate.toISOString().slice(0,10) !== selectedDate || this.config.today && selectedDate > this.config.today) { this.error = this.config.labels.validation.invalid; return; }
            let row = JSON.parse(JSON.stringify(this.draft));
            for(const key of ['_clinical_jaw_state','_clinical_had_jaws','_clinical_manual_quantity','tooth_entry','tooth_entry_invalid','date_entry','_default_date'])delete row[key];
            row._clinical_key ||= this.rowKey();
            if (!this.isFixation()) row.lab_links = [];
            // Only explicit addition stages confirmation; Fill remains unconfirmed.
            row.lab_links.forEach(link => { link.confirmed = true; });
            if (row.lab_links.length && !['zirconia','temporary_crown','denture','implant_denture'].includes(row.type)) { delete row.quantity; delete row.material; delete row.jaw; }
            if (row.type !== 'implantation') row.implant_overrides = [];
            if (row.direction !== 'therapy') { delete row.source_visit_item_id; delete row.source_visit_id; delete row.source_inferred; delete row.source_confirmed; delete row.catalog_treatment_case_id; }
            if (row.type !== 'implantation') row.implant_overrides = row.implant_overrides.filter(o => row.teeth.includes(o.tooth));
            if (['extraction','filling','root_canal','restoration'].includes(row.type) && row.teeth.length) row.quantity = row.teeth.length;
            if (this.editing === null) this.rows = [...this.rows,row]; else this.rows = this.rows.map((r,i) => i === this.editing ? row : r);
            const direction = row.direction; this.reset(direction);
        },
        edit(index) { if (this.dirty && !confirm(this.config.labels.discard_draft)) return; this.editing = index; this.draft = JSON.parse(JSON.stringify(this.rows[index])); this.draft.teeth = (this.draft.teeth || []).map(String); this.draft.lab_links ||= []; this.draft.implant_overrides ||= []; this.draft._clinical_jaw_state=JSON.stringify([this.draft.upper_quantity || '',this.draft.lower_quantity || '']);this.draft._clinical_had_jaws=this.hasJawQuantities(); this.syncDraft(); this.$nextTick(() => this.syncDraft()); },
        remove(index) { if (confirm(this.config.labels.remove_procedure)) { this.rows = this.rows.filter((r,i) => i !== index); if (this.editing === index) this.reset(); else if (this.editing > index) this.editing--; } },
        date(value) { return value ? value.slice(0,10).split('-').reverse().join('.') : '—'; },
        location(row) { return (row.teeth || []).join(', ') || this.config.labels.jaws[row.jaw] || this.config.labels.sides[row.side] || row.location || [...new Set((row.lab_links || []).map(l => this.config.labels.jaws[l.jaw]).filter(Boolean))].join(', ') || '—'; },
        materials(row) { return [...new Map([row.material, ...(row.lab_links || []).map(link => link.material)].filter(Boolean).map(material => material.trim()).filter(Boolean).map(material => [material.toLocaleLowerCase(), material])).values()]; },
        orthopedicDetails(row) { return row.direction === 'orthopedics' ? ['shade','cement'].filter(key => String(row[key] || '').trim()).map(key => ({label:this.config.labels[key],value:row[key]})) : []; },
        details(row) { return [[row.upper_quantity ? (this.config.labels.short_upper||'Upper')+' '+row.upper_quantity : '',row.lower_quantity ? (this.config.labels.short_lower||'Lower')+' '+row.lower_quantity : ''].filter(Boolean).join(', '),row.manufacturer_name || this.config.options.find(o => Number(o.id) === Number(row.manufacturer_id))?.name, row.graft_name || this.config.options.find(o => Number(o.id) === Number(row.graft_id))?.name, ...this.materials(row), row.diameter ? 'Ø'+row.diameter : '', row.length ? row.length+' mm' : '', row.description, row.notes].filter(Boolean).join(' · '); },
    };
})
