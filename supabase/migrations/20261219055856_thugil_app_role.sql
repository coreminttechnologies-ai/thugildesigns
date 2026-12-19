-- Website login role starts disabled; set its password and enable LOGIN only in the private hosting setup.
create role thugil_app nologin inherit in role thugil_backend;
comment on role thugil_app is 'Restricted Thugil PHP application role. Enable login with a unique password only during deployment.';
