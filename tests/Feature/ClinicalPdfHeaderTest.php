<?php

test('PDF headers retain doctors and only inferred therapy source labels with dates confined to procedure cells', function (string $language) {
    $row = ['date'=>'02.01.2020','procedure'=>'Synthetic procedure','location'=>'21','quantity'=>1,'display_details'=>['Shade: A2','Cement: Fuji'],'jaw_quantities'=>'','provenance'=>null];
    $visit = ['doctor'=>'Synthetic Doctor','date'=>'HEADER DATE MUST NOT APPEAR','procedures'=>[$row, [...$row,'date'=>'03.02.2023']],'notes'=>null,'recommendations'=>null];
    $document = ['language'=>$language,'labels'=>__('clinical',[],$language),'patient'=>['name'=>'Synthetic Patient','number'=>'001','birth_date'=>null],
        'period'=>'all','visits'=>[$visit,[...$visit,'doctor'=>'Therapist','procedures'=>[[...$row,'provenance'=>'inferred']]]],
        'logo'=>null,'fontFamily'=>'Segoe UI','clinic'=>['address'=>'Synthetic','telephone'=>'Synthetic']];
    $html = view('exports.clinical-history',$document)->render();
    expect($html)->toContain('Synthetic Doctor','Therapist','Shade: A2','Cement: Fuji','<td>02.01.2020</td>','<td>03.02.2023</td>')
        ->not->toContain('HEADER DATE MUST NOT APPEAR','Source: visit records (inferred).');
    expect(substr_count($html,'data-clinical-source-note'))->toBe(1);
    preg_match_all('~class="visit-meta".*?</td>~s',$html,$headers);
    expect($headers[0][0])->not->toContain('data-clinical-source-note');
    expect($headers[0][1])->toContain(__('clinical.derived_visit_provenance',[],$language));
})->with(['ka','en']);
