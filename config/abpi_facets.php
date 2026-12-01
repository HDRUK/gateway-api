<?php

/*
|--------------------------------------------------------------------------
| ABPI BioBanks filter categories
|--------------------------------------------------------------------------
| The ABPI survey answers these as free text, so the filters sort each
| answer into categories by matching the patterns below (case-insensitive
| regular expressions, without delimiters). A record can fall in several
| categories; one that matches none is "Other". The survey text itself is
| stored unchanged - edit these lists and run `typesense:reindex datasets`
| to re-sort every record.
|
| Draft for internal review (2026-12-01): built from the design's list and
| the terms used in the survey.
*/

return [

    'therapeuticArea' => [
        'path' => 'diseaseAreaSamplesAndData.therapeuticArea',
        'categories' => [
            'Oncology' => ['oncolog', 'cancer', 'tumou?r', 'haemato-oncolog'],
            'Cardiovascular' => ['cardio', 'heart'],
            'Neurology' => ['neurolog', 'neurodegenerat', 'neuroscien', 'neuropatholog', 'neuroinflamm', 'dementia', 'cogniti'],
            'Metabolic & diabetes' => ['\bmetabolic\b', 'cardiometabolic', 'diabet', 'endocrin'],
            'Mental health' => ['psychiatr', 'mental health', 'psycholog', 'behavioural'],
            'Population & life course' => ['population', 'life ?course', 'epidemiolog', 'public health', '\bsocial\b', 'multi-domain', 'inequalit', 'developmental', 'environmental health', 'occupational', 'nutrition', '\bdiet\b'],
            'Respiratory' => ['respirat', '\bcopd\b', '\blung'],
            'Immunology & rheumatology' => ['immun', 'rheumat', 'inflammation'],
            'Musculoskeletal' => ['musculoskeletal', 'orthopaed', '\bbone', 'mineralised'],
            'Haematology' => ['haemat', 'blood donation', 'transplant', 'cell and gene therap'],
            'Infectious disease' => ['infect', 'covid', 'vaccin', 'virolog'],
            'Ageing' => ['ageing', 'geriatric'],
            'Gastroenterology & hepatology' => ['gastro', 'hepat', '\bliver'],
            'Reproductive & maternal' => ['obstetric', 'maternal', 'reproduct', "women's health", 'fetal', 'neonat'],
            'Paediatrics' => ['paediatric', 'child', 'adolescen'],
            'Rare disease' => ['\brare\b'],
            'Genetics & omics' => ['genetic', 'genomic', '-?omic\b', 'omics', 'microbiome'],
            // "multiple" and "systemic" also start disease names, which are not pan-disease.
            'Pan-disease' => ['pan-disease', '\bmultiple\b(?! sclerosis| myeloma)', 'multi-specialty', 'cross-cutting', 'general health', '\bsystemic\b(?! lupus| sclerosis)'],
            // Anchored: "dent" is inside student, incident, independent.
            'Dental & oral health' => ['\bdental', '\bdentist', 'oral health'],
            'Ophthalmology' => ['ophthalm'],
        ],
    ],

    'sampleType' => [
        'path' => 'diseaseAreaSamplesAndData.sampleTypes',
        'categories' => [
            'Blood' => ['\bblood\b(?! pressure)', 'serum', 'plasma', 'buffy coat', '\bpbmcs?\b'],
            'DNA / RNA' => ['\bdna\b', '\brna\b', 'genotyp', 'methylation'],
            'Tissue (FFPE / frozen)' => ['tissue', '\bffpe\b', 'biops', 'tumou?r', 'formalin', 'fresh-?frozen', 'frozen sections', '\bblocks?\b', 'surgical'],
            'Urine' => ['urine'],
            'Saliva & swabs' => ['saliva', 'buccal', 'swab', 'sputum'],
            'Stool' => ['faec', 'stool', '\bfeces'],
            'Cerebrospinal fluid' => ['\bcsf\b', 'cerebrospinal'],
            'Brain & post-mortem' => ['brain', 'post-?mortem'],
            'Bone, marrow & joint' => ['\bbone', 'marrow', 'cartilage', 'synovial', 'teeth'],
            'Cells & cell lines' => ['cell lines?', '\bcells\b', 'stem cell'],
            'Cord blood & placenta' => ['cord blood', 'umbilical', 'placenta'],
        ],
    ],

    'dataHeld' => [
        'path' => 'diseaseAreaSamplesAndData.clinicalDataTypes',
        'categories' => [
            'Clinical & medical history' => ['clinical', 'diagnos', 'medical history', 'treatment', 'medication', 'outcome'],
            'Linked health records' => ['linked', 'linkage', 'health records?', '\behrs?\b', 'electronic', '\bhes\b', 'primary care', 'hospital', 'registr'],
            'Questionnaires & lifestyle' => ['questionnaire', 'lifestyle', '\bdiet\b', 'smoking', 'alcohol', 'physical activity', 'interview', 'socioeconomic'],
            'Demographics' => ['demographic'],
            // Anchored: "mental" is inside environmental, experimental.
            'Cognitive & mental health' => ['cogniti', '\bmental', 'psych'],
            'Physical measurements' => ['anthropometr', 'height', 'weight', 'blood pressure', 'physical measure', 'body composition', '\becg\b'],
            'Imaging' => ['imaging', '\bmri\b', '\bct\b', '\bscans?\b', 'x-ray', 'ultrasound', '\bdexa\b', '\bpet\b'],
            'Genomic & omics' => ['genom', 'genetic', 'genotyp', '\bwgs\b', 'sequencing', '\barray\b', 'omics', 'methylation', '\bgwas\b'],
            'Pathology' => ['patholog', 'histolog', 'tumou?r', '\bgrade\b', '\bstage\b'],
            'Biomarkers & lab tests' => ['biomarker', 'biochem', 'laborator', 'lab tests', 'assay', 'blood tests'],
            'Mortality & survival' => ['mortality', '\bdeath', 'survival'],
        ],
    ],

    // Shown on the dataset page, not a filter. "UK-wide" is dropped when a
    // nation is named too (AbpiFacetClassifier::categoriesFor).
    'nation' => [
        'path' => 'identification.geographicLocation',
        'categories' => [
            'England' => ['england', 'london', 'manchester', 'birmingham', 'leeds', 'oxford', 'cambridge', 'bristol', 'newcastle', 'liverpool', 'sheffield', 'nottingham', 'leicester', 'southampton', 'exeter', 'norwich', '\byork\b'],
            'Scotland' => ['scotland', 'scottish', 'glasgow', 'edinburgh', 'dundee', 'aberdeen'],
            'Wales' => ['wales', 'welsh', 'cardiff', 'swansea'],
            'Northern Ireland' => ['northern ireland', 'belfast'],
            'UK-wide' => ['\buk\b', 'united kingdom', 'nationwide', 'great britain'],
        ],
    ],

];
