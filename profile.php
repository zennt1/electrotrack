<?php
require_once __DIR__.'/config/database.php'; require_once __DIR__.'/config/app.php'; require_login();
$pageTitle='My profile'; $active='profile'; $id=(int)current_user()['user_id'];
$q=$pdo->prepare("SELECT user_id,full_name,username,email,role,address,contact_number FROM users WHERE user_id=?"); $q->execute([$id]); $profile=$q->fetch();
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!csrf_valid($_POST['csrf']??null)) flash('Session expired. Please try again.','danger');
    elseif (($_POST['action']??'')==='photo') {
        if (empty($_FILES['photo']) || $_FILES['photo']['error']!==UPLOAD_ERR_OK) flash('Choose a profile image.','danger');
        else { $tmp=$_FILES['photo']['tmp_name']; $mime=(new finfo(FILEINFO_MIME_TYPE))->file($tmp); $ext=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'][$mime]??null; if(!$ext || (int)$_FILES['photo']['size']>2*1024*1024) flash('Use JPG, PNG, or WEBP up to 2 MB.','danger'); else { $dir=__DIR__.'/uploads/profiles'; if(!is_dir($dir)) mkdir($dir,0755,true); $name='user_'.$id.'_'.bin2hex(random_bytes(8)).'.'.$ext; if(move_uploaded_file($tmp,$dir.'/'.$name)){ $pdo->prepare('UPDATE users SET profile_photo=? WHERE user_id=?')->execute(['uploads/profiles/'.$name,$id]); flash('Profile photo updated.'); } else flash('Unable to save image.','danger'); } }
    } else {
        $address=trim($_POST['address']??''); $contact=trim($_POST['contact_number']??'');
        if (strlen($address)>2000 || strlen($contact)>30) flash('Please check the address and contact number fields.','danger');
        else {
            try { $s=$pdo->prepare("UPDATE users SET address=?,contact_number=? WHERE user_id=?"); $s->execute([$address?:null,$contact?:null,$id]); flash('Contact information updated successfully.'); }
            catch(PDOException $e){ flash('Could not update your contact information.','danger'); }
        }
    }
    redirect('/electrotrack/profile.php');
}
require __DIR__.'/includes/header.php'; ?>
<div class="page-heading"><div><div class="eyebrow">ACCOUNT SETTINGS</div><h1>My profile</h1><p>You can update your contact number and address. Account identity and access are managed by the administrator.</p></div></div>
<div class="content-card mb-3" style="max-width:760px"><h3 class="h5">Profile photo</h3><form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="photo"><div class="d-flex gap-3 align-items-center"><input class="form-control" type="file" name="photo" accept="image/jpeg,image/png,image/webp" required><button class="btn btn-primary">Upload photo</button></div><small class="text-muted">JPG, PNG, or WEBP up to 2 MB. Your photo appears in the dashboard header.</small></form></div><div class="content-card profile-card"><form method="post" data-animate-form><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><div class="row g-3"><div class="col-md-6"><label class="form-label">Full name</label><input class="form-control" value="<?=e($profile['full_name'])?>" disabled></div><div class="col-md-6"><label class="form-label">Username</label><input class="form-control" value="<?=e($profile['username'])?>" disabled></div><div class="col-md-6"><label class="form-label">Email address</label><input class="form-control" value="<?=e($profile['email']??'')?>" disabled></div><div class="col-md-6"><label class="form-label">Role</label><input class="form-control" value="<?=e(ucfirst($profile['role']))?>" disabled></div><div class="col-md-6"><label class="form-label">Contact number</label><input class="form-control" name="contact_number" maxlength="30" value="<?=e($profile['contact_number']??'')?>"></div><div class="col-12"><label class="form-label">Address</label><textarea class="form-control" name="address" rows="3" maxlength="2000"><?=e($profile['address']??'')?></textarea></div></div><div class="mt-4"><button class="btn btn-primary">Save contact information</button></div></form></div>
<?php require __DIR__.'/includes/footer.php'; ?>
