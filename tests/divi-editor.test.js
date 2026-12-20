const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const root = path.join(__dirname,'..');
const source = fs.readFileSync(path.join(root,'assets/js/divi.js'),'utf8');
const expected=JSON.parse(fs.readFileSync(path.join(root,'includes/builders/divi/module.json'),'utf8'));
test('Divi 5 Visual Builder registration matches frontend module metadata',()=>{
    let hook, module;
    const window={vendor:{wp:{hooks:{addAction(name,key,fn){assert.equal(name,'divi.moduleLibrary.registerModuleLibraryStore.after');hook=fn;}}}},divi:{moduleLibrary:{registerModule(meta,config){assert.deepEqual(JSON.parse(JSON.stringify(meta)),expected);module=config;}},module:{ModuleContainer:'ModuleContainer'}},React:{createElement:(type,props,...children)=>({type,props,children})}};
    vm.runInNewContext(source,{window});
    hook();
    const tree=module.renderers.edit({attrs:{component:{innerContent:{desktop:{value:'azura_top_tracks'}}},station:{innerContent:{desktop:{value:'all'}}}},elements:{styleComponents:()=>null}});
    assert.equal(tree.type,'ModuleContainer');
    assert.equal(tree.children[1].children[0].children[0],'AzuraCast Top Tracks');
    assert.equal(tree.children[1].children[1].children[0],'all · Preview on the published page.');
});
test('Divi script is inert when the builder is absent',()=>assert.doesNotThrow(()=>vm.runInNewContext(source,{window:{}})));
