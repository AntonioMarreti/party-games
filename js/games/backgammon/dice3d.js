/* Backgammon 3D WebGL Rounded Dice Renderer + cannon-es Rigid-Body Physics
 * Watertight rounded-cube mesh, analytical carved pips, Blinn-Phong + Fresnel rim lighting,
 * tilted 3D perspective camera, real ground-plane contact shadows, and cannon-es dynamics.
 */
(function (global) {
    'use strict';

    // Local mesh face normals in DIE_FRAG:
    // +Z: 1, +X: 2, +Y: 3, -Y: 4, -X: 5, -Z: 6
    const FACE_LOCAL_NORMALS = {
        1: [0, 0, 1],
        2: [1, 0, 0],
        3: [0, 1, 0],
        4: [0, -1, 0],
        5: [-1, 0, 0],
        6: [0, 0, -1]
    };

    // Quaternions rotating each local face normal to world +Y (upward on XZ board)
    const FACE_UP_QUAT = {
        1: quatFromAxisAngle(1, 0, 0, -Math.PI / 2),
        2: quatFromAxisAngle(0, 0, 1, Math.PI / 2),
        3: [0, 0, 0, 1],
        4: quatFromAxisAngle(1, 0, 0, Math.PI),
        5: quatFromAxisAngle(0, 0, 1, -Math.PI / 2),
        6: quatFromAxisAngle(1, 0, 0, Math.PI / 2)
    };

    // === 1. MINIMAL 4x4 MATRIX & QUATERNION MATH ===
    function mat4Perspective(fovY, aspect, near, far) {
        const f = 1.0 / Math.tan(fovY / 2);
        const nf = 1 / (near - far);
        return new Float32Array([
            f / aspect, 0, 0, 0,
            0, f, 0, 0,
            0, 0, (far + near) * nf, -1,
            0, 0, 2 * far * near * nf, 0
        ]);
    }

    function mat4LookAt(eye, target, up) {
        let zx = eye[0] - target[0], zy = eye[1] - target[1], zz = eye[2] - target[2];
        let len = Math.hypot(zx, zy, zz) || 1;
        zx /= len; zy /= len; zz /= len;

        let xx = up[1] * zz - up[2] * zy;
        let xy = up[2] * zx - up[0] * zz;
        let xz = up[0] * zy - up[1] * zx;
        len = Math.hypot(xx, xy, xz) || 1;
        xx /= len; xy /= len; xz /= len;

        const yx = zy * xz - zz * xy;
        const yy = zz * xx - zx * xz;
        const yz = zx * xy - zy * xx;

        return new Float32Array([
            xx, yx, zx, 0,
            xy, yy, zy, 0,
            xz, yz, zz, 0,
            -(xx * eye[0] + xy * eye[1] + xz * eye[2]),
            -(yx * eye[0] + yy * eye[1] + yz * eye[2]),
            -(zx * eye[0] + zy * eye[1] + zz * eye[2]),
            1
        ]);
    }

    function mat4Mul(a, b) {
        const out = new Float32Array(16);
        for (let c = 0; c < 4; c++) {
            const b0 = b[c * 4], b1 = b[c * 4 + 1], b2 = b[c * 4 + 2], b3 = b[c * 4 + 3];
            out[c * 4] = a[0] * b0 + a[4] * b1 + a[8] * b2 + a[12] * b3;
            out[c * 4 + 1] = a[1] * b0 + a[5] * b1 + a[9] * b2 + a[13] * b3;
            out[c * 4 + 2] = a[2] * b0 + a[6] * b1 + a[10] * b2 + a[14] * b3;
            out[c * 4 + 3] = a[3] * b0 + a[7] * b1 + a[11] * b2 + a[15] * b3;
        }
        return out;
    }

    function mat4FromQuatTransScale(q, tx, ty, tz, sx, sy, sz) {
        const x = q[0], y = q[1], z = q[2], w = q[3];
        const x2 = x + x, y2 = y + y, z2 = z + z;
        const xx = x * x2, xy = x * y2, xz = x * z2;
        const yy = y * y2, yz = y * z2, zz = z * z2;
        const wx = w * x2, wy = w * y2, wz = w * z2;

        return new Float32Array([
            (1 - (yy + zz)) * sx, (xy + wz) * sx, (xz - wy) * sx, 0,
            (xy - wz) * sy, (1 - (xx + zz)) * sy, (yz + wx) * sy, 0,
            (xz + wy) * sz, (yz - wx) * sz, (1 - (xx + yy)) * sz, 0,
            tx, ty, tz, 1
        ]);
    }

    function quatNormalize(q) {
        const len = Math.hypot(q[0], q[1], q[2], q[3]) || 1;
        return [q[0] / len, q[1] / len, q[2] / len, q[3] / len];
    }

    function quatConjugate(q) {
        return [-q[0], -q[1], -q[2], q[3]];
    }

    function quatRotateVec3(q, v) {
        const qx = q[0], qy = q[1], qz = q[2], qw = q[3];
        const vx = v[0], vy = v[1], vz = v[2];
        const ix = qw * vx + qy * vz - qz * vy;
        const iy = qw * vy + qz * vx - qx * vz;
        const iz = qw * vz + qx * vy - qy * vx;
        const iw = -qx * vx - qy * vy - qz * vz;
        return [
            ix * qw + iw * -qx + iy * -qz - iz * -qy,
            iy * qw + iw * -qy + iz * -qx - ix * -qz,
            iz * qw + iw * -qz + ix * -qy - iy * -qx
        ];
    }

    function quatSlerp(a, b, t) {
        let bx = b[0], by = b[1], bz = b[2], bw = b[3];
        let dot = a[0] * bx + a[1] * by + a[2] * bz + a[3] * bw;
        if (dot < 0) {
            dot = -dot;
            bx = -bx; by = -by; bz = -bz; bw = -bw;
        }
        if (dot > 0.9995) {
            return quatNormalize([
                a[0] + t * (bx - a[0]),
                a[1] + t * (by - a[1]),
                a[2] + t * (bz - a[2]),
                a[3] + t * (bw - a[3])
            ]);
        }
        const theta0 = Math.acos(Math.min(1, Math.max(-1, dot)));
        const theta = theta0 * t;
        const sinTheta = Math.sin(theta);
        const sinTheta0 = Math.sin(theta0);
        const s0 = Math.cos(theta) - dot * sinTheta / sinTheta0;
        const s1 = sinTheta / sinTheta0;
        return [
            s0 * a[0] + s1 * bx,
            s0 * a[1] + s1 * by,
            s0 * a[2] + s1 * bz,
            s0 * a[3] + s1 * bw
        ];
    }

    function quatFromAxisAngle(ax, ay, az, angle) {
        const len = Math.hypot(ax, ay, az) || 1;
        const half = angle * 0.5;
        const s = Math.sin(half) / len;
        return [ax * s, ay * s, az * s, Math.cos(half)];
    }

    function quatMul(a, b) {
        const ax = a[0], ay = a[1], az = a[2], aw = a[3];
        const bx = b[0], by = b[1], bz = b[2], bw = b[3];
        return [
            aw * bx + ax * bw + ay * bz - az * by,
            aw * by - ax * bz + ay * bw + az * bx,
            aw * bz + ax * by - ay * bx + az * bw,
            aw * bw - ax * bx - ay * by - az * bz
        ];
    }

    function detectTopFace(q) {
        const localUp = quatRotateVec3(quatConjugate(q), [0, 1, 0]);
        let bestFace = 1;
        let bestDot = -Infinity;
        for (let f = 1; f <= 6; f++) {
            const n = FACE_LOCAL_NORMALS[f];
            const d = localUp[0] * n[0] + localUp[1] * n[1] + localUp[2] * n[2];
            if (d > bestDot) {
                bestDot = d;
                bestFace = f;
            }
        }
        return bestFace;
    }

    function getCubeRemapQuat(desiredFace, landedFace) {
        if (desiredFace === landedFace) return [0, 0, 0, 1];
        const a = FACE_LOCAL_NORMALS[desiredFace] || [0, 0, 1];
        const b = FACE_LOCAL_NORMALS[landedFace] || [0, 0, 1];
        const dot = a[0] * b[0] + a[1] * b[1] + a[2] * b[2];
        if (dot < -0.5) {
            const perp = Math.abs(a[0]) < 0.5 ? [1, 0, 0] : [0, 1, 0];
            return quatFromAxisAngle(perp[0], perp[1], perp[2], Math.PI);
        }
        const cx = a[1] * b[2] - a[2] * b[1];
        const cy = a[2] * b[0] - a[0] * b[2];
        const cz = a[0] * b[1] - a[1] * b[0];
        return quatFromAxisAngle(cx, cy, cz, Math.PI / 2);
    }

    // === 2. WATERTIGHT SUBDIVIDED ROUNDED-CUBE MESH GENERATOR ===
    function buildRoundedCubeGeometry(subdiv, radius) {
        const inner = 1.0 - radius;
        const positions = [];
        const normals = [];
        const indices = [];

        // 6 faces: [rightAxis, upAxis, normalAxis]
        const faces = [
            [[1, 0, 0], [0, 1, 0], [0, 0, 1]],   // +Z (1)
            [[-1, 0, 0], [0, 1, 0], [0, 0, -1]], // -Z (6)
            [[0, 0, -1], [0, 1, 0], [1, 0, 0]],  // +X (2)
            [[0, 0, 1], [0, 1, 0], [-1, 0, 0]],  // -X (5)
            [[1, 0, 0], [0, 0, -1], [0, 1, 0]],  // +Y (3)
            [[1, 0, 0], [0, 0, 1], [0, -1, 0]]   // -Y (4)
        ];

        let vertBase = 0;
        for (let f = 0; f < 6; f++) {
            const [axU, axV, axN] = faces[f];
            for (let iy = 0; iy <= subdiv; iy++) {
                // Non-linear spacing packs extra resolution near the rounded bevel edges
                const tv = (iy / subdiv) * 2 - 1;
                const v = Math.sign(tv) * Math.pow(Math.abs(tv), 0.78);
                for (let ix = 0; ix <= subdiv; ix++) {
                    const tu = (ix / subdiv) * 2 - 1;
                    const u = Math.sign(tu) * Math.pow(Math.abs(tu), 0.78);

                    const px = axU[0] * u + axV[0] * v + axN[0];
                    const py = axU[1] * u + axV[1] * v + axN[1];
                    const pz = axU[2] * u + axV[2] * v + axN[2];

                    const cx = Math.max(-inner, Math.min(inner, px));
                    const cy = Math.max(-inner, Math.min(inner, py));
                    const cz = Math.max(-inner, Math.min(inner, pz));

                    let nx = px - cx;
                    let ny = py - cy;
                    let nz = pz - cz;
                    const len = Math.hypot(nx, ny, nz) || 1;
                    nx /= len; ny /= len; nz /= len;

                    positions.push(cx + nx * radius, cy + ny * radius, cz + nz * radius);
                    normals.push(nx, ny, nz);
                }
            }

            const row = subdiv + 1;
            for (let iy = 0; iy < subdiv; iy++) {
                for (let ix = 0; ix < subdiv; ix++) {
                    const a = vertBase + iy * row + ix;
                    const b = a + 1;
                    const c = a + row;
                    const d = c + 1;
                    indices.push(a, b, d, a, d, c);
                }
            }
            vertBase += row * row;
        }

        return {
            positions: new Float32Array(positions),
            normals: new Float32Array(normals),
            indices: new Uint16Array(indices)
        };
    }

    // === 3. SHADERS ===
    const DIE_VERT = `
        attribute vec3 aPos;
        attribute vec3 aNorm;
        uniform mat4 uProj;
        uniform mat4 uModel;
        varying vec3 vLocalPos;
        varying vec3 vWorldNorm;
        varying vec3 vWorldPos;
        void main() {
            vLocalPos = aPos;
            vec4 wp = uModel * vec4(aPos, 1.0);
            vWorldPos = wp.xyz;
            vWorldNorm = normalize(mat3(uModel) * aNorm);
            gl_Position = uProj * wp;
        }
    `;

    const DIE_FRAG = `
        precision mediump float;
        varying vec3 vLocalPos;
        varying vec3 vWorldNorm;
        varying vec3 vWorldPos;
        uniform vec3 uBaseColor;
        uniform vec3 uEdgeColor;
        uniform vec3 uPipColor;
        uniform vec3 uCamPos;
        uniform float uOpacity;

        // Returns (pipMask, dimpleDx, dimpleDy) for a single pip at (cx, cy)
        vec3 evalPip(vec2 uv, vec2 center, float r) {
            vec2 d = uv - center;
            float dist = length(d);
            float mask = 1.0 - smoothstep(r - 0.028, r + 0.022, dist);
            // Smooth concave bowl normal tilt inside the pip
            float rim = smoothstep(r * 0.25, r, dist) * mask;
            vec2 grad = dist > 0.001 ? (d / dist) * rim : vec2(0.0);
            return vec3(mask, grad.x, grad.y);
        }

        vec3 mergePip(vec3 a, vec3 b) {
            return b.x > a.x ? b : a;
        }

        vec3 sampleFacePips(vec2 uv, int faceId) {
            float r = 0.165;
            float o = 0.43;
            vec3 res = vec3(0.0);
            if (faceId == 1) {
                res = evalPip(uv, vec2(0.0, 0.0), r * 1.15);
            } else if (faceId == 2) {
                res = mergePip(evalPip(uv, vec2(-o, o), r), evalPip(uv, vec2(o, -o), r));
            } else if (faceId == 3) {
                res = mergePip(evalPip(uv, vec2(-o, o), r), evalPip(uv, vec2(0.0, 0.0), r));
                res = mergePip(res, evalPip(uv, vec2(o, -o), r));
            } else if (faceId == 4) {
                res = mergePip(evalPip(uv, vec2(-o, o), r), evalPip(uv, vec2(o, o), r));
                res = mergePip(res, evalPip(uv, vec2(-o, -o), r));
                res = mergePip(res, evalPip(uv, vec2(o, -o), r));
            } else if (faceId == 5) {
                res = mergePip(evalPip(uv, vec2(-o, o), r), evalPip(uv, vec2(o, o), r));
                res = mergePip(res, evalPip(uv, vec2(0.0, 0.0), r));
                res = mergePip(res, evalPip(uv, vec2(-o, -o), r));
                res = mergePip(res, evalPip(uv, vec2(o, -o), r));
            } else if (faceId == 6) {
                res = mergePip(evalPip(uv, vec2(-o, o), r), evalPip(uv, vec2(o, o), r));
                res = mergePip(res, evalPip(uv, vec2(-o, 0.0), r));
                res = mergePip(res, evalPip(uv, vec2(o, 0.0), r));
                res = mergePip(res, evalPip(uv, vec2(-o, -o), r));
                res = mergePip(res, evalPip(uv, vec2(o, -o), r));
            }
            return res;
        }

        void main() {
            vec3 ap = abs(vLocalPos);
            int faceId = 0;
            vec2 faceUV = vec2(0.0);
            float flatFactor = 0.0;

            if (ap.z >= ap.x && ap.z >= ap.y) {
                flatFactor = smoothstep(0.94, 0.992, ap.z);
                if (vLocalPos.z > 0.0) {
                    faceId = 1;
                    faceUV = vec2(vLocalPos.x, vLocalPos.y);
                } else {
                    faceId = 6;
                    faceUV = vec2(-vLocalPos.x, vLocalPos.y);
                }
            } else if (ap.x >= ap.y && ap.x >= ap.z) {
                flatFactor = smoothstep(0.94, 0.992, ap.x);
                if (vLocalPos.x > 0.0) {
                    faceId = 2;
                    faceUV = vec2(-vLocalPos.z, vLocalPos.y);
                } else {
                    faceId = 5;
                    faceUV = vec2(vLocalPos.z, vLocalPos.y);
                }
            } else {
                flatFactor = smoothstep(0.94, 0.992, ap.y);
                if (vLocalPos.y > 0.0) {
                    faceId = 3;
                    faceUV = vec2(vLocalPos.x, -vLocalPos.z);
                } else {
                    faceId = 4;
                    faceUV = vec2(vLocalPos.x, vLocalPos.z);
                }
            }

            vec3 pipInfo = flatFactor > 0.05 ? sampleFacePips(faceUV, faceId) : vec3(0.0);
            float pipMask = pipInfo.x * flatFactor;

            // Subtle ivory warmth gradient across bevel vs flat face
            vec3 albedo = mix(uEdgeColor, uBaseColor, flatFactor);
            albedo = mix(albedo, uPipColor, pipMask);

            vec3 N = normalize(vWorldNorm);
            vec3 V = normalize(uCamPos - vWorldPos);

            // Key light (warm top-left-above) + cool rim fill light in +Y-up XZ-board space
            vec3 L1 = normalize(vec3(-0.32, 0.84, -0.44));
            vec3 L2 = normalize(vec3(0.55, 0.76, 0.35));

            float diff1 = max(dot(N, L1), 0.0);
            float diff2 = max(dot(N, L2), 0.0);

            vec3 H1 = normalize(L1 + V);
            float specPow = mix(42.0, 14.0, pipMask);
            float spec = pow(max(dot(N, H1), 0.0), specPow) * mix(0.32, 0.06, pipMask);

            // Subtle Fresnel sheen along rounded corners
            float fresnel = pow(1.0 - max(dot(N, V), 0.0), 3.0) * 0.14 * (1.0 - pipMask);

            // Soft recessed ambient occlusion inside each carved pip
            float pipAO = mix(1.0, 0.82, pipMask);

            vec3 ambient = albedo * vec3(0.54, 0.55, 0.58);
            vec3 diffuse = albedo * (diff1 * vec3(0.52, 0.51, 0.49) + diff2 * vec3(0.16, 0.18, 0.21));
            vec3 color = (ambient + diffuse) * pipAO + vec3(1.0, 0.99, 0.97) * (spec + fresnel);

            gl_FragColor = vec4(clamp(color, 0.0, 1.0), uOpacity);
        }
    `;

    const SHADOW_VERT = `
        attribute vec2 aQuad;
        uniform mat4 uProj;
        uniform vec3 uPos;
        uniform float uScale;
        varying vec2 vUV;
        void main() {
            vUV = aQuad;
            vec3 wp = vec3(uPos.x + aQuad.x * uScale, uPos.y, uPos.z + aQuad.y * uScale);
            gl_Position = uProj * vec4(wp, 1.0);
        }
    `;

    const SHADOW_FRAG = `
        precision mediump float;
        varying vec2 vUV;
        uniform float uAlpha;
        void main() {
            // Soft rounded-square contact shadow
            vec2 q = abs(vUV) - vec2(0.42);
            float dist = length(max(q, 0.0)) + min(max(q.x, q.y), 0.0);
            float alpha = (1.0 - smoothstep(-0.08, 0.56, dist)) * uAlpha;
            gl_FragColor = vec4(0.02, 0.04, 0.09, alpha);
        }
    `;

    function compileShader(gl, type, src) {
        const s = gl.createShader(type);
        gl.shaderSource(s, src);
        gl.compileShader(s);
        if (!gl.getShaderParameter(s, gl.COMPILE_STATUS)) {
            gl.deleteShader(s);
            return null;
        }
        return s;
    }

    function createProgram(gl, vSrc, fSrc) {
        const vs = compileShader(gl, gl.VERTEX_SHADER, vSrc);
        const fs = compileShader(gl, gl.FRAGMENT_SHADER, fSrc);
        if (!vs || !fs) return null;
        const p = gl.createProgram();
        gl.attachShader(p, vs);
        gl.attachShader(p, fs);
        gl.linkProgram(p);
        gl.deleteShader(vs);
        gl.deleteShader(fs);
        if (!gl.getProgramParameter(p, gl.LINK_STATUS)) {
            gl.deleteProgram(p);
            return null;
        }
        return p;
    }

    // Real 3D rigid-body simulation via cannon-es (120 Hz fixed step)
    function runCannonAttempt(CANNON, cfg, seed) {
        let s = seed >>> 0;
        const rand = () => {
            s = (s * 1664525 + 1013904223) >>> 0;
            return s / 4294967296;
        };

        const world = new CANNON.World();
        world.gravity.set(0, -36, 0);
        world.broadphase = new CANNON.SAPBroadphase(world);
        world.solver.iterations = 8;
        world.allowSleep = true;

        const boardMat = new CANNON.Material('board');
        const dieMat = new CANNON.Material('die');
        const wallMat = new CANNON.Material('wall');

        world.addContactMaterial(new CANNON.ContactMaterial(boardMat, dieMat, {
            friction: 0.36,
            restitution: 0.62,
            contactEquationStiffness: 1e7,
            contactEquationRelaxation: 3
        }));
        world.addContactMaterial(new CANNON.ContactMaterial(dieMat, dieMat, {
            friction: 0.25,
            restitution: 0.62
        }));
        world.addContactMaterial(new CANNON.ContactMaterial(wallMat, dieMat, {
            friction: 0.12,
            restitution: 0.52
        }));

        // Horizontal board plane at Y = 0
        const floor = new CANNON.Body({ mass: 0, material: boardMat });
        floor.addShape(new CANNON.Plane());
        floor.quaternion.setFromEuler(-Math.PI / 2, 0, 0);
        world.addBody(floor);

        // Soft containment walls so dice stay inside the visible board stage
        const wx = cfg.wallX || 2.5;
        const wz = cfg.wallZ || 2.1;
        const wallDefs = [
            { pos: [-wx, 0, 0], euler: [0, Math.PI / 2, 0] },
            { pos: [wx, 0, 0], euler: [0, -Math.PI / 2, 0] },
            { pos: [0, 0, -wz], euler: [0, 0, 0] },
            { pos: [0, 0, wz], euler: [0, Math.PI, 0] }
        ];
        for (let i = 0; i < wallDefs.length; i++) {
            const wd = wallDefs[i];
            const wb = new CANNON.Body({ mass: 0, material: wallMat });
            wb.addShape(new CANNON.Plane());
            wb.position.set(wd.pos[0], wd.pos[1], wd.pos[2]);
            wb.quaternion.setFromEuler(wd.euler[0], wd.euler[1], wd.euler[2]);
            world.addBody(wb);
        }

        // Low pitched ridge along the central board bar (x = 0) so dice can fly over it
        // in mid-air but roll off to either half instead of resting on top of the bar/hinges.
        const barRidge = new CANNON.Body({ mass: 0, material: wallMat });
        barRidge.addShape(new CANNON.Box(new CANNON.Vec3(0.22, 0.22, wz + 0.2)));
        barRidge.position.set(0, -0.06, 0);
        barRidge.quaternion.setFromEuler(0, 0, Math.PI / 4);
        world.addBody(barRidge);

        const count = cfg.count || 2;
        const signZ = cfg.fromSide === 'opponent' ? -1 : 1;
        const bodies = [];
        const stats = [];

        for (let i = 0; i < count; i++) {
            const b = new CANNON.Body({
                mass: 1,
                material: dieMat,
                linearDamping: 0.08,
                angularDamping: 0.14,
                sleepSpeedLimit: 0.12,
                sleepTimeLimit: 0.12
            });
            b.addShape(new CANNON.Box(new CANNON.Vec3(0.5, 0.5, 0.5)));

            const baseStartX = count === 1
                ? (cfg.fromSide === 'opponent' ? -0.9 : 0.9)
                : (i === 0 ? -1.65 : 1.45);
            const sx = baseStartX + (rand() - 0.5) * 0.45;
            const sy = 3.35 + i * 0.35 + rand() * 0.35;
            const sz = signZ * (1.65 + (rand() - 0.5) * 0.28);

            b.position.set(sx, sy, sz);
            b.velocity.set(
                (-sx * 0.92) + (rand() - 0.5) * 1.1,
                -0.8 + (rand() - 0.5) * 0.9,
                (-sz * 1.05) + (rand() - 0.5) * 0.9
            );
            b.angularVelocity.set(
                (rand() > 0.5 ? 1 : -1) * (10 + rand() * 6),
                (rand() - 0.5) * 8,
                (rand() > 0.5 ? 1 : -1) * (10 + rand() * 6)
            );
            b.quaternion.setFromEuler(rand() * 6.28, rand() * 6.28, rand() * 6.28);
            world.addBody(b);
            bodies.push(b);
            stats.push({
                contacts: [],
                prevVy: b.velocity.y,
                bounces: 0,
                peaks: [0, 0, 0],
                settleSec: null
            });
        }

        const dt = 1 / 120;
        const maxSteps = Math.ceil((cfg.maxDurationSec || 1.95) / dt);
        const frames = [];
        let allSettledFor = 0;

        for (let step = 0; step <= maxSteps; step++) {
            const t = step * dt;
            const frameDice = [];
            let allCalm = true;

            for (let i = 0; i < count; i++) {
                const b = bodies[i];
                const st = stats[i];
                const h = b.position.y - 0.5;

                frameDice.push({
                    x: b.position.x,
                    y: b.position.y,
                    z: b.position.z,
                    q: [b.quaternion.x, b.quaternion.y, b.quaternion.z, b.quaternion.w]
                });

                if (st.bounces > 0 && st.bounces <= 3 && h > st.peaks[st.bounces - 1]) {
                    st.peaks[st.bounces - 1] = h;
                }
                if (st.prevVy < -2.0 && b.velocity.y > 0.4 && h < 0.45) {
                    st.bounces++;
                    st.contacts.push({
                        t,
                        vyBefore: st.prevVy,
                        vyAfter: b.velocity.y
                    });
                }
                st.prevVy = b.velocity.y;

                const speed = b.velocity.length();
                const angSpeed = b.angularVelocity.length();
                if (t > 0.35 && Math.abs(b.position.x) < 0.56 && b.position.y < 0.85 && speed < 1.2) {
                    const pushDir = b.position.x >= 0 ? 1 : -1;
                    b.velocity.x += pushDir * 0.22;
                }
                const isCalm = t > 0.45 && speed < 0.10 && angSpeed < 0.22 && Math.abs(h) < 0.025 && Math.abs(b.position.x) >= 0.56;
                if (isCalm && st.settleSec === null) {
                    st.settleSec = t;
                }
                if (!isCalm) {
                    allCalm = false;
                }
            }

            frames.push(frameDice);

            if (allCalm) {
                allSettledFor += dt;
                if (allSettledFor >= 0.08) break;
            } else {
                allSettledFor = 0;
            }

            world.step(dt);
        }

        const lastFrame = frames[frames.length - 1];
        const diceTelemetry = [];
        let valid = true;
        let maxBounce1 = 0;

        for (let i = 0; i < count; i++) {
            const b = bodies[i];
            const st = stats[i];
            const lf = lastFrame[i];
            const hEnd = Math.abs(lf.y - 0.5);
            const speedEnd = b.velocity.length();
            const angEnd = b.angularVelocity.length();
            const landedFace = detectTopFace(lf.q);
            const c0 = st.contacts[0] || null;
            if (st.peaks[0] > maxBounce1) maxBounce1 = st.peaks[0];

            if (hEnd > 0.025 || speedEnd > 0.18 || angEnd > 0.35 || !c0 || Math.abs(lf.x) < 0.56) {
                valid = false;
            }

            diceTelemetry.push({
                firstContactSec: c0 ? +c0.t.toFixed(3) : null,
                vyBefore: c0 ? +c0.vyBefore.toFixed(3) : null,
                vyAfter: c0 ? +c0.vyAfter.toFixed(3) : null,
                bounce1Height: +st.peaks[0].toFixed(3),
                bounce2Height: +st.peaks[1].toFixed(3),
                settleSec: st.settleSec !== null ? +st.settleSec.toFixed(3) : +((frames.length - 1) * dt).toFixed(3),
                landedFace,
                finalPos: { x: +lf.x.toFixed(3), y: +lf.y.toFixed(3), z: +lf.z.toFixed(3) }
            });
        }

        if (maxBounce1 < 0.45) {
            valid = false;
        }

        return {
            valid,
            seed,
            dt,
            durationMs: (frames.length - 1) * dt * 1000,
            frames,
            diceTelemetry
        };
    }

    function getDiceDprCap() {
        const ua = typeof navigator !== 'undefined' ? String(navigator.userAgent || '') : '';
        const cap = /Android/i.test(ua) ? 1.75 : 2.0;
        return Math.min(global.devicePixelRatio || 1, cap);
    }

    function simulateCannonRoll(CANNON, cfg) {
        const baseSeed = cfg.seed != null
            ? (cfg.seed >>> 0)
            : (((Date.now() ^ Math.floor(Math.random() * 0x7fffffff)) >>> 0) || 1337);
        let best = null;
        for (let attempt = 0; attempt < 4; attempt++) {
            const res = runCannonAttempt(CANNON, cfg, (baseSeed + attempt * 977) >>> 0);
            if (res.valid) return res;
            if (!best) best = res;
        }
        return best;
    }

    class BackgammonDice3D {
        constructor(stageEl) {
            this.stageEl = stageEl;
            this.canvas = null;
            this.gl = null;
            this.dieProg = null;
            this.shadowProg = null;
            this.buffers = null;
            this.rafId = null;
            this.activeToken = 0;
            this.disposed = false;
            this.contextLost = false;
            this.width = 320;
            this.height = 380;
            this.dpr = getDiceDprCap();
            this.fovY = 38 * Math.PI / 180;
            this.tiltRad = 26 * Math.PI / 180;
            this._lastRollLayout = null;
            this.lastRollTelemetry = null;
            this._hasRenderedSettled = false;
            this._settledKey = '';
            this._prewarmQueue = { me: [], opponent: [] };
            this._prewarmTimer = null;
            this._prewarmIdleId = null;
            this._onContextLost = this._handleContextLost.bind(this);
            this._onContextRestored = this._handleContextRestored.bind(this);
            this._init();
        }

        _init() {
            if (!this.stageEl || typeof document === 'undefined' || typeof document.createElement !== 'function') {
                return;
            }
            const canvas = document.createElement('canvas');
            canvas.className = 'bg-dice-webgl-canvas';
            canvas.setAttribute('aria-hidden', 'true');
            canvas.addEventListener('webglcontextlost', this._onContextLost, false);
            canvas.addEventListener('webglcontextrestored', this._onContextRestored, false);

            const attrs = {
                alpha: true,
                antialias: true,
                depth: true,
                premultipliedAlpha: true,
                powerPreference: 'default',
                preserveDrawingBuffer: false
            };
            const gl = canvas.getContext('webgl', attrs) || canvas.getContext('experimental-webgl', attrs);
            if (!gl) {
                canvas.removeEventListener('webglcontextlost', this._onContextLost);
                canvas.removeEventListener('webglcontextrestored', this._onContextRestored);
                return;
            }

            this.canvas = canvas;
            this.gl = gl;
            this._settledState = null;
            this._onContextLostCb = null;
            if (!this._initGLResources()) {
                this.dispose();
                return;
            }
            this.stageEl.innerHTML = '';
            this.stageEl.appendChild(canvas);
            this.resize();
            this.schedulePrewarm(40);
        }

        setContextLostCallback(cb) {
            this._onContextLostCb = typeof cb === 'function' ? cb : null;
        }

        _initGLResources() {
            const gl = this.gl;
            if (!gl) return false;

            const dieProg = createProgram(gl, DIE_VERT, DIE_FRAG);
            const shadowProg = createProgram(gl, SHADOW_VERT, SHADOW_FRAG);
            if (!dieProg || !shadowProg) return false;

            const geo = buildRoundedCubeGeometry(9, 0.25);

            const posBuf = gl.createBuffer();
            gl.bindBuffer(gl.ARRAY_BUFFER, posBuf);
            gl.bufferData(gl.ARRAY_BUFFER, geo.positions, gl.STATIC_DRAW);

            const normBuf = gl.createBuffer();
            gl.bindBuffer(gl.ARRAY_BUFFER, normBuf);
            gl.bufferData(gl.ARRAY_BUFFER, geo.normals, gl.STATIC_DRAW);

            const idxBuf = gl.createBuffer();
            gl.bindBuffer(gl.ELEMENT_ARRAY_BUFFER, idxBuf);
            gl.bufferData(gl.ELEMENT_ARRAY_BUFFER, geo.indices, gl.STATIC_DRAW);

            const shadowBuf = gl.createBuffer();
            gl.bindBuffer(gl.ARRAY_BUFFER, shadowBuf);
            gl.bufferData(gl.ARRAY_BUFFER, new Float32Array([
                -1, -1, 1, -1, -1, 1,
                -1, 1, 1, -1, 1, 1
            ]), gl.STATIC_DRAW);

            this.dieProg = dieProg;
            this.shadowProg = shadowProg;
            this.buffers = {
                posBuf,
                normBuf,
                idxBuf,
                idxCount: geo.indices.length,
                shadowBuf
            };

            this.dieLocs = {
                aPos: gl.getAttribLocation(dieProg, 'aPos'),
                aNorm: gl.getAttribLocation(dieProg, 'aNorm'),
                uProj: gl.getUniformLocation(dieProg, 'uProj'),
                uModel: gl.getUniformLocation(dieProg, 'uModel'),
                uBaseColor: gl.getUniformLocation(dieProg, 'uBaseColor'),
                uEdgeColor: gl.getUniformLocation(dieProg, 'uEdgeColor'),
                uPipColor: gl.getUniformLocation(dieProg, 'uPipColor'),
                uCamPos: gl.getUniformLocation(dieProg, 'uCamPos'),
                uOpacity: gl.getUniformLocation(dieProg, 'uOpacity')
            };

            this.shadowLocs = {
                aQuad: gl.getAttribLocation(shadowProg, 'aQuad'),
                uProj: gl.getUniformLocation(shadowProg, 'uProj'),
                uPos: gl.getUniformLocation(shadowProg, 'uPos'),
                uScale: gl.getUniformLocation(shadowProg, 'uScale'),
                uAlpha: gl.getUniformLocation(shadowProg, 'uAlpha')
            };

            gl.enable(gl.DEPTH_TEST);
            gl.depthFunc(gl.LEQUAL);
            gl.enable(gl.CULL_FACE);
            gl.cullFace(gl.BACK);
            gl.enable(gl.BLEND);
            gl.blendFunc(gl.SRC_ALPHA, gl.ONE_MINUS_SRC_ALPHA);
            gl.clearColor(0, 0, 0, 0);
            return true;
        }

        _handleContextLost(e) {
            e.preventDefault();
            this.contextLost = true;
            this.stopLoop();
            this._cancelPrewarm();
            this._hasRenderedSettled = false;
            this._settledKey = '';
            if (this._onContextLostCb) {
                this._onContextLostCb();
            }
        }

        _handleContextRestored() {
            this.contextLost = false;
            this._hasRenderedSettled = false;
            this._settledKey = '';
            this._initGLResources();
            this.resize();
            this._redrawSettled();
            this.schedulePrewarm(40);
        }

        isReady() {
            return Boolean(!this.disposed && !this.contextLost && this.gl && this.canvas && this.dieProg);
        }

        attachTo(stageEl) {
            if (!stageEl || !this.canvas) return;
            const moved = this.canvas.parentNode !== stageEl;
            this.stageEl = stageEl;
            if (moved) {
                stageEl.innerHTML = '';
                stageEl.appendChild(this.canvas);
                this._hasRenderedSettled = false;
                this._settledKey = '';
                this.resize();
            } else if (!this.width || !this.height) {
                this.resize();
            }
        }

        resize() {
            if (!this.canvas || !this.stageEl || !this.gl) return;
            const rect = typeof this.stageEl.getBoundingClientRect === 'function'
                ? this.stageEl.getBoundingClientRect()
                : { width: 320, height: 380 };
            const w = Math.max(1, Math.round(rect.width || 320));
            const h = Math.max(1, Math.round(rect.height || 380));
            this.dpr = getDiceDprCap();
            const pw = Math.round(w * this.dpr);
            const ph = Math.round(h * this.dpr);
            const changed = this.canvas.width !== pw || this.canvas.height !== ph;
            if (changed) {
                this.canvas.width = pw;
                this.canvas.height = ph;
                this._hasRenderedSettled = false;
                this._settledKey = '';
            }
            this.width = w;
            this.height = h;
            this.gl.viewport(0, 0, pw, ph);
            if (changed && this._prewarmQueue) {
                const { wallX, wallZ } = this._getWallBounds('playing');
                const isStale = (list) => list.some(entry =>
                    Math.abs(entry.wallX - wallX) > 0.15 || Math.abs(entry.wallZ - wallZ) > 0.15
                );
                if (isStale(this._prewarmQueue.me) || isStale(this._prewarmQueue.opponent)) {
                    this._clearPrewarmQueue();
                    if (!this.rafId) this.schedulePrewarm(40);
                }
            }
            if (changed && !this.rafId && this._settledState) {
                this._redrawSettled();
            }
        }

        stopLoop() {
            if (this.rafId && typeof cancelAnimationFrame === 'function') {
                cancelAnimationFrame(this.rafId);
            }
            this.rafId = null;
        }

        clear() {
            this.stopLoop();
            this.activeToken++;
            this._settledState = null;
            this._lastRollLayout = null;
            this._hasRenderedSettled = false;
            this._settledKey = '';
            if (this.gl && !this.contextLost) {
                this.gl.clear(this.gl.COLOR_BUFFER_BIT | this.gl.DEPTH_BUFFER_BIT);
            }
        }

        _getWallBounds(mode = 'playing') {
            const dieSizePx = mode === 'starting' ? 44 : 40;
            const cam = this._getCameraMatrices(dieSizePx);
            const halfWorldH = cam.visibleWorldH * 0.5;
            const halfWorldW = halfWorldH * cam.aspect;
            return {
                wallX: Math.max(1.8, Math.min(2.75, halfWorldW * 0.76)),
                wallZ: Math.max(1.6, Math.min(2.35, halfWorldH * 0.68))
            };
        }

        _nextPrewarmSide() {
            if (!this._prewarmQueue) return null;
            const meLen = this._prewarmQueue.me.length;
            const oppLen = this._prewarmQueue.opponent.length;
            if (meLen >= 2 && oppLen >= 2) return null;
            return meLen <= oppLen ? 'me' : 'opponent';
        }

        _cancelPrewarm() {
            if (this._prewarmTimer != null) {
                clearTimeout(this._prewarmTimer);
                this._prewarmTimer = null;
            }
            if (this._prewarmIdleId != null) {
                if (typeof global.cancelIdleCallback === 'function') {
                    global.cancelIdleCallback(this._prewarmIdleId);
                }
                this._prewarmIdleId = null;
            }
        }

        _clearPrewarmQueue() {
            if (this._prewarmQueue) {
                this._prewarmQueue.me.length = 0;
                this._prewarmQueue.opponent.length = 0;
            }
        }

        _prewarmOne(forcedSide = null) {
            if (this.disposed || this.contextLost || !this.isReady()) return false;
            const CANNON = global.CANNON;
            if (typeof CANNON !== 'object' || typeof CANNON.World !== 'function') return false;
            const side = (forcedSide === 'me' || forcedSide === 'opponent') ? forcedSide : this._nextPrewarmSide();
            if (!side) return false;
            if (this._prewarmQueue[side].length >= 2) return false;
            const { wallX, wallZ } = this._getWallBounds('playing');
            const sim = simulateCannonRoll(CANNON, {
                count: 2,
                fromSide: side,
                wallX,
                wallZ,
                maxDurationSec: 2.0
            });
            if (!sim || !Array.isArray(sim.frames) || sim.frames.length === 0) return false;
            this._prewarmQueue[side].push({
                sim,
                wallX,
                wallZ,
                count: 2,
                mode: 'playing',
                fromSide: side
            });
            return true;
        }

        schedulePrewarm(delayMs = 40) {
            if (this.disposed || this.contextLost || !this.isReady()) return;
            const CANNON = global.CANNON;
            if (typeof CANNON !== 'object' || typeof CANNON.World !== 'function') return;
            if (this._prewarmTimer != null || this._prewarmIdleId != null) return;
            if (!this._nextPrewarmSide()) return;

            const runOne = () => {
                this._prewarmTimer = null;
                this._prewarmIdleId = null;
                if (this.disposed || this.contextLost || !this.isReady()) return;
                if (this.rafId) {
                    this.schedulePrewarm(120);
                    return;
                }
                this._prewarmOne();
                if (this._nextPrewarmSide()) {
                    this.schedulePrewarm(40);
                }
            };

            const waitMs = Math.max(0, Number.isFinite(Number(delayMs)) ? Number(delayMs) : 40);
            if (typeof global.requestIdleCallback === 'function') {
                this._prewarmTimer = setTimeout(() => {
                    this._prewarmTimer = null;
                    if (this.disposed || this.contextLost || !this.isReady()) return;
                    this._prewarmIdleId = global.requestIdleCallback(runOne, { timeout: 200 });
                }, waitMs);
            } else {
                this._prewarmTimer = setTimeout(runOne, waitMs);
            }
        }

        _takePrewarmedSim(count, mode, fromSide, wallX, wallZ) {
            if (count !== 2 || mode !== 'playing') return null;
            if (fromSide !== 'me' && fromSide !== 'opponent') return null;
            const bucket = this._prewarmQueue && this._prewarmQueue[fromSide];
            if (!Array.isArray(bucket) || bucket.length === 0) return null;
            while (bucket.length > 0) {
                const entry = bucket.shift();
                if (
                    entry &&
                    entry.sim &&
                    Math.abs(entry.wallX - wallX) <= 0.15 &&
                    Math.abs(entry.wallZ - wallZ) <= 0.15
                ) {
                    return entry.sim;
                }
            }
            return null;
        }

        _getCameraMatrices(dieSizePx) {
            const aspect = this.width / Math.max(1, this.height);
            const visibleWorldH = Math.max(4.0, this.height / Math.max(16, dieSizePx));
            const camDist = visibleWorldH / (2 * Math.tan(this.fovY / 2));
            const eye = [
                0,
                camDist * Math.cos(this.tiltRad),
                camDist * Math.sin(this.tiltRad)
            ];
            const view = mat4LookAt(eye, [0, 0, 0], [0, 1, 0]);
            const proj = mat4Perspective(this.fovY, aspect, 0.5, 120);
            const viewProj = mat4Mul(proj, view);
            return { eye, viewProj, visibleWorldH, aspect };
        }

        _renderFrame(actors, dieSizePx) {
            const gl = this.gl;
            if (!gl || this.contextLost) return;

            const cam = this._getCameraMatrices(dieSizePx);

            gl.clear(gl.COLOR_BUFFER_BIT | gl.DEPTH_BUFFER_BIT);

            // 1. Soft ground contact shadow pass on Y = 0.002 (XZ board plane)
            gl.useProgram(this.shadowProg);
            gl.depthMask(false);
            gl.disable(gl.CULL_FACE);
            gl.bindBuffer(gl.ARRAY_BUFFER, this.buffers.shadowBuf);
            gl.enableVertexAttribArray(this.shadowLocs.aQuad);
            gl.vertexAttribPointer(this.shadowLocs.aQuad, 2, gl.FLOAT, false, 0, 0);
            gl.uniformMatrix4fv(this.shadowLocs.uProj, false, cam.viewProj);

            for (let i = 0; i < actors.length; i++) {
                const a = actors[i];
                const h = Math.max(0, a.curY - 0.5);
                const sMul = a.scaleMul || 1.0;
                const op = a.opacity != null ? a.opacity : 1.0;

                // Directional shadow projection onto board plane Y = 0
                const shadowX = a.curX + h * 0.28;
                const shadowZ = a.curZ + h * 0.22;
                const shadowScale = 0.5 * sMul * (1.22 + h * 0.22);
                const shadowAlpha = Math.max(0.07, (0.44 - h * 0.10) * op);

                gl.uniform3f(this.shadowLocs.uPos, shadowX, 0.002, shadowZ);
                gl.uniform1f(this.shadowLocs.uScale, shadowScale);
                gl.uniform1f(this.shadowLocs.uAlpha, shadowAlpha);
                gl.drawArrays(gl.TRIANGLES, 0, 6);
            }

            // 2. Solid rounded-cube 3D dice pass (physics scale: unit cube = 1.0, half-extent = 0.5)
            gl.depthMask(true);
            gl.enable(gl.CULL_FACE);
            gl.useProgram(this.dieProg);
            gl.uniformMatrix4fv(this.dieLocs.uProj, false, cam.viewProj);
            gl.uniform3f(this.dieLocs.uCamPos, cam.eye[0], cam.eye[1], cam.eye[2]);

            gl.bindBuffer(gl.ARRAY_BUFFER, this.buffers.posBuf);
            gl.enableVertexAttribArray(this.dieLocs.aPos);
            gl.vertexAttribPointer(this.dieLocs.aPos, 3, gl.FLOAT, false, 0, 0);

            gl.bindBuffer(gl.ARRAY_BUFFER, this.buffers.normBuf);
            gl.enableVertexAttribArray(this.dieLocs.aNorm);
            gl.vertexAttribPointer(this.dieLocs.aNorm, 3, gl.FLOAT, false, 0, 0);

            gl.bindBuffer(gl.ELEMENT_ARRAY_BUFFER, this.buffers.idxBuf);

            for (let i = 0; i < actors.length; i++) {
                const a = actors[i];
                const sMul = a.scaleMul || 1.0;
                const hs = 0.5 * sMul;
                const op = a.opacity != null ? a.opacity : 1.0;
                const model = mat4FromQuatTransScale(a.curQuat, a.curX, a.curY, a.curZ, hs, hs, hs);
                gl.uniformMatrix4fv(this.dieLocs.uModel, false, model);
                gl.uniform1f(this.dieLocs.uOpacity, op);

                if (a.color === 'black') {
                    gl.uniform3f(this.dieLocs.uBaseColor, 0.16, 0.21, 0.30);
                    gl.uniform3f(this.dieLocs.uEdgeColor, 0.09, 0.13, 0.20);
                    gl.uniform3f(this.dieLocs.uPipColor, 0.96, 0.97, 0.99);
                } else {
                    gl.uniform3f(this.dieLocs.uBaseColor, 0.97, 0.98, 0.995);
                    gl.uniform3f(this.dieLocs.uEdgeColor, 0.87, 0.90, 0.94);
                    gl.uniform3f(this.dieLocs.uPipColor, 0.07, 0.10, 0.18);
                }

                gl.drawElements(gl.TRIANGLES, this.buffers.idxCount, gl.UNSIGNED_SHORT, 0);
            }
        }

        renderSettled(diceStates, options = {}) {
            if (!this.isReady() || !Array.isArray(diceStates) || diceStates.length === 0) {
                return false;
            }
            const nextKey = diceStates
                .map(d => `${Number(d.value)}:${d.used ? 1 : 0}:${d.color || 'white'}`)
                .join('|');
            if (
                this._hasRenderedSettled &&
                !this.rafId &&
                this._settledKey === nextKey &&
                this.canvas &&
                this.canvas.parentNode === this.stageEl
            ) {
                this.schedulePrewarm(40);
                return true;
            }
            this.stopLoop();
            this.resize();
            this._settledState = {
                diceStates: diceStates.map(d => ({ value: Number(d.value), used: Boolean(d.used), color: d.color || 'white' })),
                options
            };
            const ok = this._redrawSettled();
            if (ok) {
                this._hasRenderedSettled = true;
                this._settledKey = nextKey;
                this.schedulePrewarm(40);
            }
            return ok;
        }

        _redrawSettled() {
            if (!this.isReady() || !this._settledState) return false;
            const { diceStates } = this._settledState;
            const isDoubles = diceStates.length === 4;
            const dieSizePx = isDoubles ? 34 : 40;

            const canReuseLayout = !isDoubles
                && this._lastRollLayout
                && this._lastRollLayout.length === diceStates.length
                && this._lastRollLayout.every((l, idx) => l.val === (Number(diceStates[idx].value) || 1));

            const cam = this._getCameraMatrices(dieSizePx);
            const halfWorldH = cam.visibleWorldH * 0.5;
            const halfWorldW = halfWorldH * cam.aspect;
            const maxSafeX = Math.max(1.35, Math.min(2.35, halfWorldW * 0.72));
            const maxSafeZ = Math.max(0.75, Math.min(1.15, halfWorldH * 0.36));

            // Deterministic hash from dice values so settled dice after reload sit
            // naturally in the left/right board halves away from the central bar (x=0)
            let seed = 17;
            for (let i = 0; i < diceStates.length; i++) {
                const v = Math.max(1, Math.min(6, Number(diceStates[i].value) || 1));
                seed = (seed * 31 + v * 19 + i * 11) % 997;
            }
            const det = (salt) => {
                const x = Math.sin(seed * 12.9898 + salt * 78.233) * 43758.5453;
                return x - Math.floor(x);
            };
            const zFlip = det(1) > 0.5 ? 1 : -1;

            const actors = diceStates.map((d, idx) => {
                const val = Math.max(1, Math.min(6, Number(d.value) || 1));
                const sMul = d.used ? 0.90 : 1.0;

                if (canReuseLayout) {
                    const saved = this._lastRollLayout[idx];
                    return {
                        color: d.color || 'white',
                        curX: saved.x,
                        curY: 0.5 * sMul,
                        curZ: saved.z,
                        curQuat: saved.quat,
                        opacity: d.used ? 0.36 : 1.0,
                        scaleMul: sMul
                    };
                }

                const baseQ = FACE_UP_QUAT[val] || FACE_UP_QUAT[1];
                let endX = 0;
                let endZ = 0;
                let yawDeg = 0;

                if (isDoubles) {
                    // Split 4 dice cleanly across left half (idx 0,1) and right half (idx 2,3)
                    // keeping |x| >= 1.12 so none sit over the central bar (x = 0)
                    const outerX = Math.min(maxSafeX, 1.85 + det(10 + idx) * 0.25);
                    const innerX = Math.min(outerX - 0.55, Math.max(1.12, 1.16 + det(20 + idx) * 0.18));
                    const zHi = Math.min(maxSafeZ, 0.42 + det(30 + idx) * 0.32);
                    const zLo = Math.min(maxSafeZ, 0.34 + det(40 + idx) * 0.28);
                    const slots = [
                        { x: -outerX, z: -zLo * zFlip, yaw: -28 + (det(50) - 0.5) * 16 },
                        { x: -innerX, z: zHi * zFlip, yaw: 24 + (det(51) - 0.5) * 16 },
                        { x: innerX, z: -zHi * zFlip, yaw: -22 + (det(52) - 0.5) * 16 },
                        { x: outerX, z: zLo * zFlip, yaw: 32 + (det(53) - 0.5) * 16 }
                    ];
                    const slot = slots[idx] || slots[0];
                    endX = slot.x;
                    endZ = slot.z;
                    yawDeg = slot.yaw;
                } else if (diceStates.length === 1) {
                    const side = det(2) > 0.5 ? 1 : -1;
                    endX = side * Math.min(maxSafeX, 1.25 + det(3) * 0.45);
                    endZ = (det(4) - 0.5) * 0.9 * maxSafeZ;
                    yawDeg = (det(5) > 0.5 ? 1 : -1) * (20 + det(6) * 20);
                } else {
                    // 2 dice: one on left half, one on right half, well away from bar x=0
                    const xMin = 1.15;
                    const xSpan = Math.max(0.25, Math.min(1.85, maxSafeX) - xMin);
                    const absX = xMin + det(10 + idx * 3) * xSpan;
                    endX = idx === 0 ? -absX : absX;
                    const zMag = Math.min(maxSafeZ, 0.22 + det(11 + idx * 3) * 0.62);
                    endZ = (idx === 0 ? -zMag : zMag) * zFlip;
                    const yawSign = idx === 0 ? -1 : 1;
                    yawDeg = yawSign * (18 + det(12 + idx * 3) * 24);
                }

                const yawQ = quatFromAxisAngle(0, 1, 0, yawDeg * Math.PI / 180);

                return {
                    color: d.color || 'white',
                    curX: endX,
                    curY: 0.5 * sMul,
                    curZ: endZ,
                    curQuat: quatNormalize(quatMul(yawQ, baseQ)),
                    opacity: d.used ? 0.36 : 1.0,
                    scaleMul: sMul
                };
            });

            this._renderFrame(actors, dieSizePx);
            return true;
        }

        startRoll(options = {}) {
            const CANNON = global.CANNON;
            if (!this.isReady() || typeof CANNON !== 'object' || typeof CANNON.World !== 'function') {
                return { resolve: () => {}, cancel: () => {}, finished: Promise.resolve() };
            }
            this._settledState = null;
            this._lastRollLayout = null;
            this._hasRenderedSettled = false;
            this._settledKey = '';
            this._cancelPrewarm();

            this.stopLoop();
            this.resize();

            const token = ++this.activeToken;
            const mode = options.mode || 'playing';
            const fromSide = options.fromSide || 'me';
            const initialValues = Array.isArray(options.initialValues) && options.initialValues.length > 0
                ? options.initialValues.map(v => Math.max(1, Math.min(6, Number(v) || 1)))
                : null;
            const count = initialValues ? initialValues.length : (Number(options.count) || 2);
            const dieColors = options.dieColors || Array.from({ length: count }, () => 'white');
            const dieSizePx = mode === 'starting' ? 44 : 40;

            const { wallX, wallZ } = this._getWallBounds(mode);
            let usedPrewarm = false;
            let sim = null;
            if (options.seed == null) {
                sim = this._takePrewarmedSim(count, mode, fromSide, wallX, wallZ);
                if (sim) usedPrewarm = true;
            }
            if (!sim) {
                sim = simulateCannonRoll(CANNON, {
                    count,
                    fromSide,
                    seed: options.seed,
                    wallX,
                    wallZ,
                    maxDurationSec: mode === 'starting' ? 1.85 : 2.0
                });
            }

            const actors = Array.from({ length: count }, (_, idx) => {
                const f0 = sim.frames[0][idx];
                return {
                    color: dieColors[idx] || 'white',
                    curX: f0.x,
                    curY: f0.y,
                    curZ: f0.z,
                    curQuat: f0.q.slice(),
                    landedFace: sim.diceTelemetry[idx].landedFace,
                    targetRemap: [0, 0, 0, 1],
                    curRemap: [0, 0, 0, 1],
                    lockTimeMs: -1,
                    locked: false,
                    finalVal: null
                };
            });

            let lastElapsedMs = 0;

            const lockTargets = (vals) => {
                actors.forEach((a, idx) => {
                    const val = Math.max(1, Math.min(6, Number(vals[idx] ?? vals[0]) || 1));
                    a.finalVal = val;
                    a.targetRemap = getCubeRemapQuat(val, a.landedFace);
                    if (lastElapsedMs <= 0) {
                        a.curRemap = a.targetRemap.slice();
                    } else {
                        a.lockTimeMs = lastElapsedMs;
                    }
                    a.locked = true;
                });
                this.lastRollTelemetry = {
                    seed: sim.seed,
                    fromPrewarm: usedPrewarm,
                    durationMs: +sim.durationMs.toFixed(1),
                    dice: sim.diceTelemetry.map((dt, idx) => ({
                        ...dt,
                        finalVal: actors[idx].finalVal
                    }))
                };
            };

            let resolvedValues = initialValues;
            let cancelled = false;
            let resolveFinished;
            const finished = new Promise(r => { resolveFinished = r; });

            if (resolvedValues) {
                lockTargets(resolvedValues);
            } else {
                this.lastRollTelemetry = {
                    seed: sim.seed,
                    fromPrewarm: usedPrewarm,
                    durationMs: +sim.durationMs.toFixed(1),
                    dice: sim.diceTelemetry.map(dt => ({ ...dt, finalVal: null }))
                };
            }

            const sampleSim = (tSec) => {
                const maxIdx = sim.frames.length - 1;
                const fIdx = Math.max(0, Math.min(maxIdx, tSec / sim.dt));
                const i0 = Math.floor(fIdx);
                const i1 = Math.min(maxIdx, i0 + 1);
                const frac = fIdx - i0;
                return { f0: sim.frames[i0], f1: sim.frames[i1], frac };
            };

            const updateActors = (rawElapsed, pausedMs) => {
                lastElapsedMs = rawElapsed;
                const holdCapSec = 0.20; // Hold in mid-air before first impact if server is slow
                const maxSec = sim.durationMs / 1000;
                let tSec = Math.max(0, (rawElapsed - pausedMs) / 1000);
                let allDone = Boolean(resolvedValues);

                if (!resolvedValues && tSec >= holdCapSec) {
                    tSec = holdCapSec;
                    allDone = false;
                } else if (tSec < maxSec) {
                    allDone = false;
                }

                const clampedSec = Math.min(maxSec, tSec);
                const { f0, f1, frac } = sampleSim(clampedSec);

                for (let i = 0; i < actors.length; i++) {
                    const a = actors[i];
                    const d0 = f0[i];
                    const d1 = f1[i];
                    a.curX = d0.x + (d1.x - d0.x) * frac;
                    a.curY = d0.y + (d1.y - d0.y) * frac;
                    a.curZ = d0.z + (d1.z - d0.z) * frac;
                    const simQ = quatSlerp(d0.q, d1.q, frac);

                    if (a.locked && a.lockTimeMs > 0) {
                        const bt = Math.max(0, Math.min(1, (rawElapsed - a.lockTimeMs) / 120));
                        a.curRemap = quatSlerp([0, 0, 0, 1], a.targetRemap, bt * bt * (3 - 2 * bt));
                    }
                    a.curQuat = quatNormalize(quatMul(simQ, a.curRemap));
                }

                return allDone;
            };

            updateActors(0, 0);
            this._renderFrame(actors, dieSizePx);

            const startedAt = typeof performance !== 'undefined' ? performance.now() : Date.now();
            let lastNow = startedAt;
            let pausedMs = 0;
            let settledUntil = 0;

            const step = (now) => {
                if (cancelled || this.disposed || this.contextLost || token !== this.activeToken) {
                    resolveFinished();
                    return;
                }
                if (global.ThemeManager && typeof global.ThemeManager.recordGameAnimationFrame === 'function') {
                    global.ThemeManager.recordGameAnimationFrame(now);
                }
                const dt = Math.max(0, Math.min(50, now - lastNow));
                lastNow = now;
                const rawElapsed = now - startedAt;

                const allDone = updateActors(rawElapsed, pausedMs);
                if (!resolvedValues) {
                    const leadSec = (rawElapsed - pausedMs) / 1000;
                    if (leadSec >= 0.20) {
                        pausedMs += dt;
                    }
                }

                this._renderFrame(actors, dieSizePx);

                if (!allDone) {
                    this.rafId = requestAnimationFrame(step);
                    return;
                }

                if (!settledUntil) {
                    settledUntil = now + 90;
                    if (typeof options.onLanded === 'function') options.onLanded();
                }
                if (now < settledUntil) {
                    this.rafId = requestAnimationFrame(step);
                    return;
                }

                this._lastRollLayout = actors.map(a => ({
                    val: a.finalVal || a.landedFace,
                    x: a.curX,
                    z: a.curZ,
                    quat: a.curQuat.slice()
                }));

                this.stopLoop();
                this.schedulePrewarm(40);
                resolveFinished();
            };

            this.rafId = requestAnimationFrame(step);

            return {
                resolve: (vals) => {
                    if (cancelled || token !== this.activeToken) return;
                    if (!Array.isArray(vals) || vals.length === 0) return;
                    resolvedValues = vals.map(v => Math.max(1, Math.min(6, Number(v) || 1)));
                    lockTargets(resolvedValues);
                },
                cancel: () => {
                    cancelled = true;
                    if (token === this.activeToken) {
                        this.clear();
                        this.schedulePrewarm(40);
                    }
                    resolveFinished();
                },
                finished
            };
        }

        dispose() {
            this.disposed = true;
            this.stopLoop();
            this._cancelPrewarm();
            this._clearPrewarmQueue();
            this._hasRenderedSettled = false;
            this._settledKey = '';
            if (this.gl) {
                try {
                    if (this.buffers) {
                        this.gl.deleteBuffer(this.buffers.posBuf);
                        this.gl.deleteBuffer(this.buffers.normBuf);
                        this.gl.deleteBuffer(this.buffers.idxBuf);
                        this.gl.deleteBuffer(this.buffers.shadowBuf);
                    }
                    if (this.dieProg) this.gl.deleteProgram(this.dieProg);
                    if (this.shadowProg) this.gl.deleteProgram(this.shadowProg);
                    const loseExt = this.gl.getExtension('WEBGL_lose_context');
                    if (loseExt) loseExt.loseContext();
                } catch (e) {
                    // ignore cleanup errors
                }
            }
            if (this.canvas) {
                this.canvas.removeEventListener('webglcontextlost', this._onContextLost);
                this.canvas.removeEventListener('webglcontextrestored', this._onContextRestored);
                if (this.canvas.parentNode) {
                    this.canvas.parentNode.removeChild(this.canvas);
                }
            }
            this.buffers = null;
            this.dieProg = null;
            this.shadowProg = null;
            this.gl = null;
            this.canvas = null;
        }
    }

    global.BackgammonDice3D = BackgammonDice3D;
})(typeof window !== 'undefined' ? window : globalThis);
