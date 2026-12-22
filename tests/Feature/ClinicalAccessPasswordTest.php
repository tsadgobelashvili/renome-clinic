<?php

use App\Models\{User,Doctor};
use App\Services\ClinicalAccountManager;
use App\Filament\Resources\Employees\Pages\ViewEmployee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('clinical access modal accepts eight character creation and updates and retains blank passwords', function (string $locale) {
    app()->setLocale($locale);
    $this->actingAs(User::factory()->create(['role'=>'owner','locale'=>$locale]));
    $doctor=\App\Models\Employee::create(['first_name'=>'Password','last_name'=>'Fixture','is_active'=>true,'position_id'=>\App\Models\EmployeePosition::where('name','Assistant')->sole()->id]);
    $service=app(ClinicalAccountManager::class);
    $input=['enabled'=>true,'email'=>'password-fixture@example.test'];
    foreach (['','1234567'] as $password) {
        try { $service->save($doctor,[...$input,'password'=>$password]); $this->fail('Invalid creation accepted'); }
        catch (ValidationException $error) { expect($error->errors()['password'][0])->toBe(__($password===''?'clinical.access_password_required':'clinical.access_password_min')); }
    }
    $page=Livewire::test(ViewEmployee::class,['record'=>$doctor->getRouteKey()])->mountAction('clinicalAccount');
    $component=$page->instance();
    $field=$component->getSchema($component->getMountedActionSchemaName())->getFlatFields()['password'];
    expect($field->getMinLength())->toBe(8);
    view()->share('errors',new \Illuminate\Support\ViewErrorBag);
    expect($component->getSchema($component->getMountedActionSchemaName())->toHtml())->toContain(__('clinical.access_password_help'));
    $page->setActionData([...$input,'password'=>'1234567'])->callMountedAction()->assertHasActionErrors(['password'=>'min']);
    $page->setActionData([...$input,'password'=>'Pass1234'])->callMountedAction()->assertHasNoActionErrors();
    $user=User::findOrFail($service->access($doctor)->user_id);
    expect(Hash::check('Pass1234',$user->password))->toBeTrue()->and($user->role)->toBe(User::ROLE_CLINICAL);
    $original=$user->password;
    $page->mountAction('clinicalAccount')->setActionData([...$input,'password'=>''])->callMountedAction()->assertHasNoActionErrors();
    expect($user->fresh()->password)->toBe($original);
    expect(fn ()=>$service->save($doctor,[...$input,'password'=>'1234567']))->toThrow(ValidationException::class);
    $page->mountAction('clinicalAccount')->setActionData([...$input,'password'=>'New12345'])->callMountedAction()->assertHasNoActionErrors();
    expect(Hash::check('New12345',$user->fresh()->password))->toBeTrue();
    $hash=$user->fresh()->password;
    $service->save($doctor,[...$input,'password'=>'']);
    expect($user->fresh()->password)->toBe($hash);
    $this->actingAs(User::factory()->create(['role'=>'administrator']));
    expect(fn ()=>$service->save($doctor,[...$input,'password'=>'Other123']))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
})->with(['ka','en']);
