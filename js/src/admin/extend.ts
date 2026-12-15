import Extend from 'flarum/common/extenders';
import app from 'flarum/admin/app';

export default [
  new Extend.Admin().setting(() => ({
    label: app.translator.trans('fof-secure-https.admin.settings.replace'),
    setting: 'fof-secure-https.proxy',
    type: 'boolean',
  })),
];
